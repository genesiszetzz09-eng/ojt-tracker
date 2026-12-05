<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/*
 * Accept student_id from the URL (?student_id=23-11810)
 * as well as from the session. If it's passed in the URL,
 * store it in the session so the rest of the app keeps
 * working from here on.
 */
if (isset($_GET['student_id']) && $_GET['student_id'] !== '') {
    $_SESSION['student_id'] = (string) $_GET['student_id'];
}

if (!isset($_SESSION['student_id']) || $_SESSION['student_id'] === '') {
    header('Location: index.php');
    exit();
}

$student_id = (string) $_SESSION['student_id'];

require_once __DIR__ . '/../db_connect.php';

$currentStatus = "";
$documentsApproved = false;
$studentRecord = null;
$studentName = '';
$studentProgram = '';
$studentSection = '';

if (empty($_SESSION['deployment_request_csrf_token'])) {
    $_SESSION['deployment_request_csrf_token'] = bin2hex(random_bytes(32));
}
$deploymentRequestCsrfToken = (string)$_SESSION['deployment_request_csrf_token'];

try {
    $studentsColl = getStudentsCollection();
    $studentRecord = $studentsColl->findOne([
        '$or' => [
            ['student_id' => $student_id],
            ['student_number' => $student_id],
            ['studentId' => $student_id],
            ['studentID' => $student_id],
            ['id_number' => $student_id],
            ['school_id' => $student_id]
        ]
    ]);
    $documentsApproved = strtolower(trim((string)($studentRecord['documents_approval_status'] ?? ''))) === 'approved'
        && (int)($studentRecord['documents_complete'] ?? 0) === 1;
    $studentName = trim(
        (string)($studentRecord['first_name'] ?? $studentRecord['firstname'] ?? $studentRecord['firstName'] ?? '') . ' ' .
        (string)($studentRecord['middle_name'] ?? $studentRecord['middlename'] ?? $studentRecord['middleName'] ?? '') . ' ' .
        (string)($studentRecord['last_name'] ?? $studentRecord['lastname'] ?? $studentRecord['lastName'] ?? '')
    );
    if ($studentName === '') {
        $studentName = trim((string)($studentRecord['full_name'] ?? $studentRecord['fullname'] ?? $studentRecord['name'] ?? ''));
    }
    $studentProgram = trim((string)(
        $studentRecord['program']
        ?? $studentRecord['academic_program']
        ?? $studentRecord['course']
        ?? ''
    ));
    $studentSection = trim((string)(
        $studentRecord['section']
        ?? $studentRecord['section_name']
        ?? $studentRecord['class_section']
        ?? $studentRecord['year_section']
        ?? ''
    ));

    $deploymentsColl = $conn->selectCollection('deployments');

    $deployment = $deploymentsColl->findOne([
        'student_id' => $student_id,
        'status' => new MongoDB\BSON\Regex('^\\s*(approved|deployed)\\s*$', 'i')
    ]);

    if ($deployment === null) {
        $deployment = $deploymentsColl->findOne(
            ['student_id' => $student_id],
            ['sort' => ['_id' => -1]]
        );
    }

    if ($deployment !== null) {
        $currentStatus = isset($deployment['status'])
            ? trim((string) $deployment['status'])
            : '';
    }

} catch (Throwable $e) {

    error_log(
        'deployment.php MongoDB error: ' . $e->getMessage()
    );

    $currentStatus = '';
    $documentsApproved = false;
}

$isApproved = in_array(strtolower(trim($currentStatus)), ['approved', 'deployed'], true);
$hasPendingRequest = strtolower(trim($currentStatus)) === 'pending';
$canSubmitCompanyRequest = $documentsApproved && !$isApproved && !$hasPendingRequest;


?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>OJTRACK - Deployment</title>

<link
    rel="stylesheet"
    href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"
    integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY="
    crossorigin=""
>

<style>

/* =========================================================
   GLOBAL
========================================================= */

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
    font-family: Arial, Helvetica, sans-serif;
}

:root {

    --header-height: 76px;

    --primary: #145214;
    --primary-light: #1f7a1f;
    --primary-dark: #0d3b0d;
    --primary-soft: #eaf7ea;
    --dark: #102510;
    --text: #253525;
    --muted: #6d7c6d;
    --white: #ffffff;
    --bg: #f7fbf7;
    --pointer-x: 50%;
    --pointer-y: 40%;

    --green: var(--primary-light);
    --dark-green: var(--primary);
    --deep-green: var(--primary-dark);
    --light-green: var(--primary-soft);
    --text-dark: var(--dark);
    --text-gray: var(--muted);

    --shadow:
        0 15px 40px rgba(20, 82, 20, 0.12);

    --shadow-hover:
        0 25px 55px rgba(20, 82, 20, 0.20);

}


/* =========================================================
   BODY
========================================================= */

body {

    min-height: 100vh;

    background:
        radial-gradient(
            560px circle at var(--pointer-x) var(--pointer-y),
            rgba(31,122,31,.14),
            transparent 70%
        ),

        radial-gradient(
            circle at 10% 10%,
            rgba(31,122,31,.06),
            transparent 30%
        ),

        radial-gradient(
            circle at 90% 85%,
            rgba(20,82,20,.04),
            transparent 30%
        ),

        linear-gradient(
            135deg,
            var(--bg) 0%,
            var(--primary-soft) 45%,
            var(--white) 100%
        );

    background-attachment: fixed;
    color: var(--text-dark);

    overflow-x: hidden;

}


/* =========================================================
   MAIN CONTAINER
========================================================= */

.container {

    width: 100%;

    min-height: 100vh;

    padding-top: var(--header-height);

    display: flex;

    flex-direction: column;

}


/* =========================================================
   HEADER
========================================================= */

.header {

    position: fixed;

    top: 0;
    left: 0;

    z-index: 1000;

    width: 100%;
    height: var(--header-height);
    min-height: var(--header-height);

    padding: 10px 24px;

    display: flex;

    align-items: center;

    justify-content: flex-start;

    color: white;

    background:
        linear-gradient(
            135deg,
            var(--primary-light),
            var(--primary),
            var(--primary-dark)
        );

    box-shadow:
        0 8px 30px rgba(20,82,20,.25);

    overflow: hidden;

}


/* Header shine */

.header::before {

    content: "";

    position: absolute;

    top: 0;

    left: -120%;

    width: 70%;

    height: 100%;

    background:
        linear-gradient(
            90deg,
            transparent,
            rgba(255,255,255,.15),
            transparent
        );

    transform: skewX(-25deg);

    animation: headerShine 6s infinite;

}

@keyframes headerShine {

    0% {
        left: -120%;
    }

    45%,
    100% {
        left: 140%;
    }

}


/* =========================================================
   BACK BUTTON
========================================================= */

.back-btn {

    position: relative;

    z-index: 2;

    min-width: 88px;
    height: 44px;

    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    padding: 0 14px;

    border: 1px solid #c9dfc9;

    border-radius: 8px;

    background: #fff;

    color: #145214;

    font: inherit;
    font-weight: 700;

    cursor: pointer;

    transition:
        background .2s ease,
        border-color .2s ease,
        box-shadow .2s ease,
        transform .2s ease;
}


.back-btn:hover {

    background: #eaf7ea;

    color: var(--primary-dark);

    border-color: #1f7a1f;

    transform: translateX(3px) translateY(-2px);

    box-shadow:
        0 8px 20px rgba(0,0,0,.20),
        0 0 0 4px rgba(31,122,31,.12);
}

.back-btn svg {

    width: 24px;
    height: 24px;
    flex: 0 0 auto;
    transition: transform .2s ease;
}

.back-btn:hover svg {
    transform: translateX(-3px);
}

.back-btn:focus-visible {

    outline: 3px solid #1f7a1f;
    outline-offset: 3px;
}

.back-btn:active {

    transform: translateX(-1px) scale(.96);
}


/* =========================================================
   CONTENT
========================================================= */

.content {

    width: 100%;

    max-width: 1450px;

    margin: auto;

    padding: 40px 45px 60px;

}


/* =========================================================
   PAGE TITLE
========================================================= */

.title {

    text-align: center;

    margin-bottom: 8px;

    font-size: 32px;

    font-weight: 800;

    color: var(--dark-green);

    animation: fadeDown .6s ease;

}


.title::after {

    content: "";

    display: block;

    width: 60px;

    height: 4px;

    margin: 12px auto 0;

    border-radius: 20px;

    background:
        linear-gradient(
            90deg,
            var(--primary),
            var(--primary-light)
        );

}

.document-approval-notice {
    max-width:720px;
    margin:18px auto 25px;
    padding:16px 20px;
    display:flex;
    align-items:flex-start;
    gap:12px;
    border:1px solid #f2d28d;
    border-radius:16px;
    background:linear-gradient(135deg,#fffaf0,#fff3d6);
    color:#75430b;
    box-shadow:0 10px 24px rgba(117,67,11,.08);
    animation:fadeDown .5s ease;
}

.document-approval-notice i {
    margin-top:2px;
    color:#b7791f;
    font-size:20px;
}

.document-approval-notice strong {
    display:block;
    margin-bottom:4px;
}

.document-approval-notice a {
    color:#145214;
    font-weight:800;
}


@keyframes fadeDown {

    from {
        opacity: 0;
        transform: translateY(-15px);
    }

    to {
        opacity: 1;
        transform: translateY(0);
    }

}


/* =========================================================
   SUBTITLE
========================================================= */

.content::before {

    content: "Submit a company for review or choose an approved company";

    display: block;

    text-align: center;

    color: #6b786b;

    font-size: 14px;

    margin-bottom: 25px;

}

.company-tools{
    display:grid;
    grid-template-columns:minmax(180px,290px) minmax(170px,230px);
    gap:12px;
    align-items:center;
    justify-content:center;
    max-width:760px;
    margin:0 auto 28px;
}

.company-search-wrap{
    position:relative;
}

.company-search-submit{
    position:absolute;
    top:50%;
    right:7px;
    width:36px;
    height:36px;
    display:grid;
    place-items:center;
    border:0;
    border-radius:9px;
    background:transparent;
    color:#567056;
    transform:translateY(-50%);
    cursor:pointer;
    transition:background .2s ease,color .2s ease,transform .2s ease;
}

.company-search-submit svg{
    width:19px;
    height:19px;
    display:block;
}

.company-search-submit:hover{
    background:#eaf7ea;
    color:var(--dark-green);
}

.company-search-submit:focus-visible{
    outline:2px solid var(--green);
    outline-offset:2px;
}

.company-search,
.department-filter{
    min-height:48px;
    border:1px solid #d5e3d5;
    border-radius:13px;
    background:rgba(255,255,255,.92);
    color:var(--text-dark);
    font-size:14px;
    font-weight:600;
    box-shadow:0 6px 18px rgba(20,82,20,.07);
    transition:border-color .2s ease,box-shadow .2s ease,transform .2s ease;
}

.company-search:focus,
.department-filter:focus{
    border-color:var(--green);
    outline:0;
    box-shadow:0 0 0 3px rgba(31,122,31,.14);
}

.company-search{
    width:100%;
    padding:12px 50px 12px 15px;
}

.department-filter{
    width:100%;
    padding:12px 14px;
    cursor:pointer;
}

.visually-hidden{
    position:absolute;
    width:1px;
    height:1px;
    padding:0;
    margin:-1px;
    overflow:hidden;
    clip:rect(0,0,0,0);
    white-space:nowrap;
    border:0;
}

@media(max-width:700px){
    .company-tools{
        grid-template-columns:minmax(0,1fr);
        margin-bottom:20px;
    }

    .company-search-wrap{
        grid-column:auto;
    }

    .department-filter{
        min-width:0;
    }
}


/* =========================================================
   CARDS GRID
========================================================= */

.cards {

    display: grid;

    grid-template-columns:
        repeat(
            auto-fit,
            minmax(300px, 1fr)
        );

    grid-auto-rows: 1fr;

    gap: 28px;

    padding: 5px;

}

.empty-state{
    grid-column:1 / -1;
    padding:26px;
    border:1px dashed #b8cdb8;
    border-radius:16px;
    background:rgba(255,255,255,.8);
    color:#526352;
    text-align:center;
    line-height:1.6;
}

.card[hidden],
.empty-state[hidden]{
    display:none;
}


/* =========================================================
   COMPANY CARD
========================================================= */

.card {

    position: relative;

    display: flex;

    flex-direction: column;

    background:
        rgba(255,255,255,.90);

    border:
        1px solid rgba(31,122,31,.10);

    border-radius: 22px;

    padding: 27px;

    overflow: hidden;

    box-shadow: var(--shadow);

    backdrop-filter: blur(12px);

    transition:
        transform .35s ease,
        box-shadow .35s ease,
        border-color .35s ease;

    animation: cardAppear .65s ease both;

}


/* stagger animation */

.card:nth-child(1) {
    animation-delay: .05s;
}

.card:nth-child(2) {
    animation-delay: .12s;
}

.card:nth-child(3) {
    animation-delay: .19s;
}


@keyframes cardAppear {

    from {
        opacity: 0;
        transform: translateY(25px);
    }

    to {
        opacity: 1;
        transform: translateY(0);
    }

}


/* top green line */

.card::before {

    content: "";

    position: absolute;

    top: 0;

    left: 0;

    width: 100%;

    height: 5px;

    background:
        linear-gradient(
            90deg,
            var(--primary),
            var(--primary-light),
            #b6dcb6
        );

}


/* decorative glow */

.card::after {

    content: "";

    position: absolute;

    width: 120px;

    height: 120px;

    right: -55px;

    top: -55px;

    border-radius: 50%;

    background:
        rgba(31,122,31,.08);

    transition: .4s ease;

}


.card:hover {

    transform:
        translateY(-10px);

    border-color:
        rgba(31,122,31,.30);

    box-shadow:
        var(--shadow-hover);

}


.card:hover::after {

    transform: scale(1.5);

    background:
        rgba(31,122,31,.12);

}


/* =========================================================
   COMPANY TITLE
========================================================= */

.card h3 {

    position: relative;

    z-index: 2;

    display: flex;

    align-items: center;

    gap: 10px;

    color: var(--dark-green);

    font-size: 20px;

    margin-bottom: 16px;

}


.card h3::before {

    content: "🏢";

    width: 38px;

    height: 38px;

    display: flex;

    align-items: center;

    justify-content: center;

    border-radius: 12px;

    background:
        #e8f6e8;

    font-size: 18px;

}


/* =========================================================
   COMPANY INFORMATION
========================================================= */

.card p {

    position: relative;

    z-index: 2;

    color: var(--text-gray);

    font-size: 14px;

    margin-bottom: 9px;

    padding-left: 3px;

}


.card p:first-of-type {

    color: var(--dark-green);

    font-weight: bold;

}


/* =========================================================
   MAP / LOCATION BOX
========================================================= */

.map {

    position: relative;

    z-index: 2;

    margin-top: 18px;

    padding: 14px 15px;

    border-radius: 13px;

    background:
        linear-gradient(
            135deg,
            #f2faf2,
            #e8f4e8
        );

    border:
        1px solid #dcecdc;

    color: #4e654e;

    font-size: 12px;

    font-weight: 600;

    overflow: hidden;

}


.map::before {

    content: "📍";

    margin-right: 7px;

}


.map::after {

    content: "";

    position: absolute;

    width: 70px;

    height: 70px;

    right: -30px;

    top: -30px;

    border-radius: 50%;

    background:
        rgba(31,122,31,.08);

}

.map-coordinates{
    position:relative;
    z-index:1;
    display:grid;
    gap:6px;
}

.map-coordinates a{
    width:fit-content;
    color:inherit;
    text-decoration:underline;
    text-decoration-color:rgba(20,82,20,.35);
    text-underline-offset:2px;
}

.map-coordinates a:hover,
.map-coordinates a:focus-visible{
    color:var(--dark-green);
    text-decoration-color:currentColor;
}

.map-coordinates a:focus-visible{
    border-radius:3px;
    outline:2px solid var(--green);
    outline-offset:3px;
}


/* =========================================================
   STATUS
========================================================= */

.status {

    position: relative;

    z-index: 2;

    margin-top: 17px;

    display: inline-flex;

    align-items: center;

    gap: 7px;

    padding: 8px 13px;

    border-radius: 30px;

    font-size: 12px;

    font-weight: 800;

    border: 1px solid transparent;

}


/* Status indicator */

.status::before {

    content: "";

    width: 7px;

    height: 7px;

    border-radius: 50%;

    background: currentColor;

}


/* =========================================================
   STATUS COLORS
========================================================= */

.pending {

    background: #fff7df;

    color: #a66a00;

    border-color: #f1d99c;

}


.pending::before {

    animation:
        pulseStatus 1.5s infinite;

}


.approved {

    background: #e4f7e6;

    color: #24752d;

    border-color: #b9dfbd;

}


.rejected {

    background: #fce7e8;

    color: #a62b35;

    border-color: #efc1c5;

}


.not-applied {

    background: #f0f2f0;

    color: #5f695f;

    border-color: #dfe3df;

}


.locked {

    background: #eef1ee;

    color: #596359;

    border-color: #d5dbd5;

}


@keyframes pulseStatus {

    0%,
    100% {
        opacity: 1;
        transform: scale(1);
    }

    50% {
        opacity: .45;
        transform: scale(.75);
    }

}


/* =========================================================
   BUTTON
========================================================= */

.btn {

    position: relative;

    z-index: 2;

    width: 100%;

    padding: 14px;

    margin-top: auto;

    border: none;

    border-radius: 13px;

    background:
        linear-gradient(
            135deg,
            var(--primary-light),
            var(--primary)
        );

    color: white;

    font-size: 14px;

    font-weight: 800;

    letter-spacing: .2px;

    cursor: pointer;

    overflow: hidden;

    transition:
        transform .25s ease,
        box-shadow .25s ease,
        background .25s ease;

    box-shadow:
        0 8px 18px rgba(31,122,31,.20);

}


/* button shine */

.btn::before {

    content: "";

    position: absolute;

    top: 0;

    left: -100%;

    width: 65%;

    height: 100%;

    background:
        linear-gradient(
            90deg,
            transparent,
            rgba(255,255,255,.25),
            transparent
        );

    transform: skewX(-25deg);

    transition: .5s;

}


.btn:hover::before {

    left: 140%;

}


.btn:hover {

    background:
        linear-gradient(
            135deg,
            var(--primary),
            var(--primary-dark)
        );

    transform:
        translateY(-2px);

    box-shadow:
        0 12px 25px rgba(31,122,31,.30);

}


.btn:active {

    transform:
        translateY(0)
        scale(.98);

}


/* =========================================================
   DISABLED BUTTON
========================================================= */

.btn:disabled {

    background:
        linear-gradient(
            135deg,
            #a5aaa5,
            #858985
        );

    color: #f5f5f5;

    cursor: not-allowed;

    box-shadow: none;

    transform: none;

}


.btn:disabled::after {

    content: " 🔒";

}


/* =========================================================
   EMPTY CARD / HIDDEN FILTER
========================================================= */

.card[style*="display: none"] {

    animation: none;

}


/* =========================================================
   CUSTOM SCROLLBAR
========================================================= */

::-webkit-scrollbar {

    width: 9px;

}


::-webkit-scrollbar-track {

    background: #eef5ee;

}


::-webkit-scrollbar-thumb {

    background:
        linear-gradient(
            var(--primary-light),
            var(--primary)
        );

    border-radius: 20px;

}


::-webkit-scrollbar-thumb:hover {

    background: var(--primary-dark);

}


/* =========================================================
   COMPANY REQUEST FORM
========================================================= */

.request-form-card{
    width:min(940px,100%);margin:0 auto 34px;padding:clamp(20px,3vw,32px);
    border:1px solid #dcebdc;border-radius:24px;
    background:linear-gradient(145deg,rgba(255,255,255,.98),rgba(246,252,246,.96));
    box-shadow:0 15px 38px rgba(20,82,20,.12);
    transition:transform .25s ease,border-color .25s ease,box-shadow .25s ease
}
.request-form-card:hover,.request-form-card:focus-within{
    transform:translateY(-2px);border-color:#b9d8b9;box-shadow:0 20px 46px rgba(20,82,20,.16)
}
.request-form-heading{display:flex;align-items:flex-start;gap:14px;margin-bottom:22px}
.request-details{min-width:0;margin:0;padding:0;border:0}
.request-details:disabled{opacity:.68}
.request-form-heading-icon{
    flex:0 0 46px;width:46px;height:46px;display:grid;place-items:center;
    border-radius:15px;color:#fff;background:linear-gradient(145deg,var(--primary),var(--primary-light));
    box-shadow:0 7px 16px rgba(20,82,20,.2);font-size:20px;
    transition:transform .25s ease,box-shadow .25s ease
}
.request-form-card:hover .request-form-heading-icon,
.request-form-card:focus-within .request-form-heading-icon{
    transform:translateY(-2px) rotate(-4deg);box-shadow:0 10px 20px rgba(20,82,20,.25)
}
.request-form-heading h3{margin:0 0 5px;color:#145214;font-size:21px}
.request-form-heading p{margin:0;color:#687668;font-size:13px;line-height:1.55}
.request-section{margin-top:17px;padding:19px;border:1px solid #e0ebe0;border-radius:17px;background:rgba(255,255,255,.82)}
.request-section-heading{display:flex;align-items:center;gap:9px;margin-bottom:16px;color:#1e641e;font-size:15px;font-weight:800}
.request-section-heading span{display:grid;place-items:center;width:30px;height:30px;border-radius:10px;color:#1f7a1f;background:#e9f7e9}
.request-fields{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.request-field{min-width:0}
.request-field.full{grid-column:1/-1}
.request-field label{display:block;margin-bottom:6px;color:#344634;font-size:12px;font-weight:700}
.request-field input{
    width:100%;min-height:44px;padding:11px 13px;border:1px solid #d5e2d5;border-radius:11px;
    outline:none;color:#1d2b1d;background:#fff;font:inherit;font-size:13px;
    transition:border-color .2s ease,box-shadow .2s ease,background .2s ease
}
.request-field input:hover{border-color:#9fc99f}
.request-field input:focus{border-color:#1f7a1f;box-shadow:0 0 0 3px rgba(31,122,31,.13);background:#fcfffc}
.request-field input[readonly]{color:#4f624f;background:#f4f8f4}
.request-field-hint{display:block;margin-top:6px;color:#768376;font-size:11px;line-height:1.45}
.company-address-entry{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:10px;align-items:stretch}
.location-action{
    min-height:44px;padding:0 15px;display:inline-flex;align-items:center;justify-content:center;gap:9px;
    border:1px solid #1f7a1f;border-radius:11px;color:#1f7a1f;background:#f3fbf3;
    font:inherit;font-size:12px;font-weight:800;cursor:pointer;
    transition:transform .2s ease,background .2s ease,color .2s ease,box-shadow .2s ease
}
.location-action:hover:not(:disabled){transform:translateY(-2px);color:#fff;background:#1f7a1f;box-shadow:0 7px 16px rgba(20,82,20,.18)}
.location-action:active:not(:disabled){transform:scale(.98)}
.location-action:disabled{border-color:#c8cec8;color:#5d665d;background:#e1e5e1;box-shadow:none;cursor:not-allowed;opacity:1;transform:none}
.location-action:focus-visible{outline:3px solid rgba(47,139,52,.28);outline-offset:3px}
.location-confirmation{min-height:20px;margin-top:9px;color:#6a786a;font-size:11px}
.location-confirmation.is-confirmed{color:#1f7a1f;font-weight:800}
.request-form-footer{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-top:18px}
.request-form-note{color:#758075;font-size:11px;line-height:1.5}
.request-submit{width:auto;min-width:210px;margin:0}
.request-submit:disabled{cursor:not-allowed}
.request-message{display:none;margin-top:14px;padding:12px 14px;border:1px solid #d8e7d8;border-radius:11px;color:#245d24;background:#f1faf1;font-size:13px;line-height:1.5}
.request-message.is-visible{display:block}
.request-message.is-error{border-color:#f0caca;color:#962b2b;background:#fff4f4}
.existing-company-heading{margin:30px 0 16px;color:#145214;font-size:21px;text-align:center}

/* =========================================================
   ADDRESS MAP OVERLAY
========================================================= */

.location-overlay[hidden]{display:none}
.location-overlay{
    position:fixed;inset:0;z-index:2000;display:grid;place-items:center;padding:20px;
    background:rgba(11,31,11,.68);backdrop-filter:blur(5px);animation:overlayFade .18s ease
}
@keyframes overlayFade{from{opacity:0}to{opacity:1}}
.location-dialog{
    width:min(850px,100%);height:min(92vh,850px);max-height:min(92vh,850px);
    display:flex;flex-direction:column;overflow:hidden;
    border:1px solid rgba(255,255,255,.75);border-radius:22px;background:#fff;
    box-shadow:0 25px 70px rgba(0,0,0,.32);animation:dialogPop .22s ease
}
@keyframes dialogPop{from{opacity:0;transform:translateY(12px) scale(.98)}to{opacity:1;transform:translateY(0) scale(1)}}
.location-dialog-header{flex:0 0 auto;display:flex;align-items:flex-start;justify-content:space-between;gap:14px;padding:20px 22px 14px}
.location-dialog-header h3{margin:0 0 5px;color:#145214;font-size:20px}
.location-dialog-header p{color:#687668;font-size:12px;line-height:1.5}
.location-dialog-body{flex:1 1 auto;min-height:0;overflow-y:auto;overscroll-behavior:contain}
.location-dialog-close{
    flex:0 0 38px;width:38px;height:38px;display:grid;place-items:center;border:1px solid #dce8dc;
    border-radius:12px;color:#476047;background:#f7fbf7;font-size:20px;cursor:pointer
}
.location-dialog-close:hover{color:#fff;background:#145214}
.location-result{margin:0 22px 12px;padding:10px 12px;border:1px solid #dcebdc;border-radius:11px;color:#405940;background:#f4faf4;font-size:12px;line-height:1.45}
.leaflet-tooltip.company-location-tooltip{
    max-width:min(340px,72vw);padding:11px 13px;border:1px solid #d5e6d5;border-radius:12px;
    color:#263826;background:#fff;box-shadow:0 10px 24px rgba(20,82,20,.2);white-space:normal
}
.company-location-tooltip-content{display:grid;gap:8px;min-width:180px}
.company-location-tooltip-title{padding-bottom:6px;border-bottom:1px solid #e5eee5;color:#145214;font-size:13px;font-weight:800}
.company-location-tooltip-row{display:grid;grid-template-columns:88px minmax(0,1fr);gap:8px;align-items:start;font-size:11px;line-height:1.4}
.company-location-tooltip-row span{color:#718071;font-weight:700}
.company-location-tooltip-row strong{min-width:0;overflow-wrap:anywhere;color:#263826;font-weight:700}
.company-location-map{height:min(50vh,430px);min-height:260px;margin:0 22px;border:1px solid #d7e3d7;border-radius:14px;overflow:hidden;background:#edf4ed}
.map-attribution{margin:9px 22px 0;color:#788478;font-size:10px}
.map-attribution a{color:#266d26}
.location-dialog-footer{flex:0 0 auto;display:flex;justify-content:flex-end;gap:10px;padding:14px 22px 18px;border-top:1px solid #e8f0e8;background:#fff}
.location-dialog-footer .btn{width:auto;min-width:140px;margin:0}
.location-dialog-footer .btn.secondary{border:1px solid #d3e1d3;color:#466046;background:#f6faf6;box-shadow:none}
.location-dialog-footer .btn.secondary:hover{color:#145214;background:#eaf7ea}
.leaflet-container{font:inherit}

@media(max-width:700px){
    .request-fields{grid-template-columns:1fr}
    .request-field.full{grid-column:auto}
    .request-form-heading h3{font-size:18px}
    .company-address-entry{grid-template-columns:1fr}
    .request-form-footer{align-items:stretch;flex-direction:column}
    .request-submit{width:100%;min-width:0}
    .location-overlay{padding:10px}
    .location-dialog{height:96vh;max-height:96vh;border-radius:17px}
    .location-dialog-header{padding:16px 16px 12px}
    .location-result{margin:0 16px 10px}
    .company-location-map{height:48vh;min-height:230px;margin:0 16px}
    .map-attribution{margin:8px 16px 0}
    .location-dialog-footer{flex-direction:column-reverse;padding:12px 16px 14px}
    .location-dialog-footer .btn{width:100%;min-width:0}
}

/* =========================================================
   FOCUS ACCESSIBILITY
========================================================= */

button:focus-visible,
select:focus-visible {

    outline: 3px solid rgba(31,122,31,.30);

    outline-offset: 3px;

}


/* =========================================================
   MOBILE
========================================================= */

@media (max-width: 768px) {

    :root {
        --header-height: 72px;
    }

    .header {

        padding: 8px 14px;

    }


    .back-btn {

        min-width: 80px;
        height: 38px;
        border-radius: 8px;

    }


    .content {

        padding:
            30px 18px 45px;

    }

    .title {

        font-size: 26px;

    }


    .content::before {

        font-size: 13px;

        line-height: 1.5;

        padding: 0 15px;

    }


    .cards {

        grid-template-columns: 1fr;

        gap: 20px;

    }


    .card {

        padding: 23px;

    }

}


/* =========================================================
   SMALL MOBILE
========================================================= */

@media (max-width: 420px) {

    :root {
        --header-height: 64px;
    }

    .back-btn {

        min-width: 76px;
        height: 36px;
        border-radius: 8px;

    }


    .content {

        padding:
            25px 12px 35px;

    }

    .title {

        font-size: 23px;

    }




    .card {

        padding: 20px;

        border-radius: 18px;

    }


    .card h3 {

        font-size: 18px;

    }

}


/* =========================================================
   REDUCED MOTION
========================================================= */

@media (prefers-reduced-motion: reduce) {

    body {
        background:
            linear-gradient(
                135deg,
                var(--bg),
                var(--primary-soft),
                var(--white)
            );
        background-attachment: scroll;
    }

    *,
    *::before,
    *::after {

        animation-duration: .01ms !important;

        animation-iteration-count: 1 !important;

        transition-duration: .01ms !important;

    }

}

</style>

</head>


<body>


<div class="container">


    <!-- =====================================================
         HEADER
    ====================================================== -->

    <header class="header">

        <button
            class="back-btn"
            type="button"
            aria-label="Back to the student homepage"
            title="Return to Homepage"
            onclick="window.location.href='Homepage.php'">
            <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
                <path d="M19 12H5M12 19l-7-7 7-7" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
            <span>Back</span>
        </button>

    </header>

    <!-- =====================================================
         CONTENT
    ====================================================== -->

    <main class="content">

        <h2 class="title">
            Pre Application Form
        </h2>

        <section class="request-form-card" aria-labelledby="companyRequestFormTitle">
            <div class="request-form-heading">
                <span class="request-form-heading-icon" aria-hidden="true">🏢</span>
                <div>
                    <h3 id="companyRequestFormTitle">Submit a Company for Review</h3>
                    <p>Enter your student and company details. Your adviser will review the request before the company is approved.</p>
                </div>
            </div>

            <form id="companyRequestForm" action="save_deployment.php" method="post">
                <input type="hidden" name="request_type" value="company_request">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($deploymentRequestCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="location_confirmed" id="locationConfirmed" value="0">

                <fieldset class="request-details" <?= $isApproved ? 'disabled' : '' ?>>
                <section class="request-section" aria-labelledby="studentInformationTitle">
                    <h4 class="request-section-heading" id="studentInformationTitle">
                        <span aria-hidden="true">👤</span>
                        Personal Information
                    </h4>
                    <div class="request-fields">
                        <div class="request-field">
                            <label for="requestStudentName">Name</label>
                            <input type="text" id="requestStudentName" name="student_name" maxlength="160" autocomplete="name" value="<?= htmlspecialchars($studentName, ENT_QUOTES, 'UTF-8') ?>" required>
                        </div>
                        <div class="request-field">
                            <label for="requestStudentProgram">Program</label>
                            <input type="text" id="requestStudentProgram" name="program" maxlength="150" value="<?= htmlspecialchars($studentProgram, ENT_QUOTES, 'UTF-8') ?>" required>
                        </div>
                        <div class="request-field">
                            <label for="requestStudentSection">Section</label>
                            <input type="text" id="requestStudentSection" name="section" maxlength="100" value="<?= htmlspecialchars($studentSection, ENT_QUOTES, 'UTF-8') ?>" required>
                        </div>
                    </div>
                </section>

                <section class="request-section" aria-labelledby="companyInformationTitle">
                    <h4 class="request-section-heading" id="companyInformationTitle">
                        <span aria-hidden="true">🏬</span>
                        Company Information
                    </h4>
                    <div class="request-fields">
                        <div class="request-field">
                            <label for="requestCompanyName">Company Name</label>
                            <input type="text" id="requestCompanyName" name="company_name" maxlength="150" autocomplete="organization" placeholder="Enter the company name" required>
                        </div>
                        <div class="request-field full">
                            <label for="requestCompanyAddress">Company Address</label>
                            <div class="company-address-entry">
                                <input type="text" id="requestCompanyAddress" name="company_address" maxlength="300" autocomplete="street-address" placeholder="Street, city, province, and country" required>
                                <button class="location-action" type="button" id="findCompanyLocation">
                                    <span aria-hidden="true">📍</span>
                                    <span id="findCompanyLocationLabel">Find Company on Map</span>
                                </button>
                            </div>
                            <small class="request-field-hint">Use a complete address so the map can find the correct location.</small>
                        </div>
                        <div class="request-field full">
                            <label for="requestCompanyDescription">Description</label>
                            <input type="text" id="requestCompanyDescription" name="company_description" maxlength="500" placeholder="What position or duties will you have at this company?">
                        </div>
                        <div class="request-field">
                            <label for="requestCompanyContact">Company Contact</label>
                            <input type="text" id="requestCompanyContact" name="company_contact" maxlength="150" autocomplete="tel" placeholder="Phone number or email" required>
                        </div>
                        <div class="request-field">
                            <label for="requestCompanyContactPerson">Contact Person</label>
                            <input type="text" id="requestCompanyContactPerson" name="contact_person" maxlength="150" autocomplete="name" placeholder="Company contact person's name" required>
                        </div>
                    </div>

                    <input type="hidden" id="requestCompanyLongitude" name="longitude">
                    <input type="hidden" id="requestCompanyLatitude" name="latitude">
                    <p class="location-confirmation" id="locationConfirmation" role="status" aria-live="polite">
                        Find the address on the map, verify the pin, and confirm the exact location.
                    </p>
                </section>
                </fieldset>

                <div class="request-message" id="companyRequestMessage" role="status" aria-live="polite"></div>
                <div class="request-form-footer">
                    <span class="request-form-note">
                        <?php if (!$documentsApproved): ?>
                            Your required documents must be approved before you can submit an OJT company request.
                        <?php elseif ($hasPendingRequest): ?>
                            You already have a pending OJT request. Wait for your adviser to review it.
                        <?php elseif ($isApproved): ?>
                            Your OJT deployment is already approved.
                        <?php else: ?>
                            Your request will be sent to your adviser for review.
                        <?php endif; ?>
                    </span>
                    <button class="btn request-submit" type="submit" id="submitCompanyRequest" <?= $canSubmitCompanyRequest ? '' : 'disabled' ?>>
                        Submit Pre Application Form
                    </button>
                </div>
            </form>
        </section>

    </main>

</div>

<div class="location-overlay" id="companyLocationOverlay" role="dialog" aria-modal="true" aria-labelledby="companyLocationTitle" hidden>
    <section class="location-dialog">
        <header class="location-dialog-header">
            <div>
                <h3 id="companyLocationTitle">Confirm Company Location</h3>
                <p>The pin is placed automatically from the company name and address. Verify the match, then confirm the location.</p>
            </div>
            <button type="button" class="location-dialog-close" id="closeCompanyLocationMap" aria-label="Close map">×</button>
        </header>
        <div class="location-dialog-body" tabindex="0" role="region" aria-label="Company location search and map">
            <div class="location-result" id="companyLocationResult" role="status" aria-live="polite">
                Search for a company address to show its location.
            </div>
            <label class="visually-hidden" for="companyLocationCandidates">Choose a matching address</label>
            <select id="companyLocationCandidates" class="location-result" hidden aria-label="Choose a matching address"></select>
            <div id="companyLocationMap" class="company-location-map" aria-label="Map for confirming the company location"></div>
            <p class="map-attribution">
                Map data © <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap contributors</a>. Address search provided by Nominatim and Photon.
            </p>
        </div>
        <footer class="location-dialog-footer">
            <button type="button" class="btn secondary" id="cancelCompanyLocation">Cancel</button>
            <button type="button" class="btn" id="confirmCompanyLocation" disabled>Confirm This Location</button>
        </footer>
    </section>
</div>

<script
    src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"
    integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo="
    crossorigin=""
></script>

<script>

const deploymentPointerGlow = window.matchMedia("(prefers-reduced-motion: reduce)");
if (!deploymentPointerGlow.matches) {
    let pointerGlowFrame = 0;
    window.addEventListener("pointermove", function(event) {
        if (event.pointerType !== "mouse" || pointerGlowFrame) {
            return;
        }

        pointerGlowFrame = window.requestAnimationFrame(function() {
            document.documentElement.style.setProperty("--pointer-x", `${event.clientX}px`);
            document.documentElement.style.setProperty("--pointer-y", `${event.clientY}px`);
            pointerGlowFrame = 0;
        });
    }, { passive: true });
}

const companyRequestForm = document.getElementById("companyRequestForm");
const companyAddressInput = document.getElementById("requestCompanyAddress");
const companyNameInput = document.getElementById("requestCompanyName");
const companyContactInput = document.getElementById("requestCompanyContact");
const companyContactPersonInput = document.getElementById("requestCompanyContactPerson");
const findCompanyLocationButton = document.getElementById("findCompanyLocation");
const findCompanyLocationLabel = document.getElementById("findCompanyLocationLabel");
const companyLocationOverlay = document.getElementById("companyLocationOverlay");
const companyLocationResult = document.getElementById("companyLocationResult");
const companyLocationCandidates = document.getElementById("companyLocationCandidates");
const companyLocationConfirmButton = document.getElementById("confirmCompanyLocation");
const closeCompanyLocationButton = document.getElementById("closeCompanyLocationMap");
const cancelCompanyLocationButton = document.getElementById("cancelCompanyLocation");
const companyLatitudeInput = document.getElementById("requestCompanyLatitude");
const companyLongitudeInput = document.getElementById("requestCompanyLongitude");
const locationConfirmedInput = document.getElementById("locationConfirmed");
const locationConfirmation = document.getElementById("locationConfirmation");
const companyRequestMessage = document.getElementById("companyRequestMessage");
const companyRequestSubmit = document.getElementById("submitCompanyRequest");
let companyLocationMap = null;
let companyLocationMarker = null;
let companyLocationResults = [];
let selectedCompanyLocation = null;
let lastGeocodeRequestAt = 0;
let locationModalTrigger = null;
let isFindingCompanyLocation = false;

function showCompanyRequestMessage(message, isError)
{
    companyRequestMessage.textContent = message;
    companyRequestMessage.classList.add("is-visible");
    companyRequestMessage.classList.toggle("is-error", Boolean(isError));
}

function clearPendingCompanyLocation(message)
{
    selectedCompanyLocation = null;
    companyLocationResults = [];
    companyLocationConfirmButton.disabled = true;
    companyLocationCandidates.hidden = true;
    companyLocationCandidates.replaceChildren();
    companyLocationResult.textContent = message;

    if (companyLocationMarker && companyLocationMap) {
        companyLocationMap.removeLayer(companyLocationMarker);
        companyLocationMarker = null;
    }
}

function resetConfirmedCompanyLocation()
{
    companyLatitudeInput.value = "";
    companyLongitudeInput.value = "";
    locationConfirmedInput.value = "0";
    if (!isFindingCompanyLocation) {
        findCompanyLocationButton.disabled = false;
        findCompanyLocationLabel.textContent = "Find Company on Map";
    }
    clearPendingCompanyLocation(
        companyLocationOverlay.hidden
            ? "Search for a company address to show its location."
            : "The company name or address changed. Search again to verify the location."
    );
    locationConfirmation.textContent =
        "Find the address on the map, verify the pin, and confirm the exact location.";
    locationConfirmation.classList.remove("is-confirmed");
    companyRequestMessage.classList.remove("is-visible", "is-error");
    companyRequestMessage.textContent = "";
}

function createCompanyLocationTooltip(description)
{
    const content = document.createElement("div");
    content.className = "company-location-tooltip-content";

    const title = document.createElement("div");
    title.className = "company-location-tooltip-title";
    title.textContent = companyNameInput.value.trim() || "Company location";
    content.appendChild(title);

    const details = [
        ["Map result", description],
        ["Address", companyAddressInput.value.trim()],
        ["Contact person", companyContactPersonInput.value.trim()],
        ["Company contact", companyContactInput.value.trim()]
    ];

    details.forEach(function(detail) {
        const row = document.createElement("div");
        row.className = "company-location-tooltip-row";

        const label = document.createElement("span");
        label.textContent = detail[0];
        const value = document.createElement("strong");
        value.textContent = detail[1] || "Not entered";

        row.append(label, value);
        content.appendChild(row);
    });

    return content;
}

function refreshCompanyLocationTooltip()
{
    if (!companyLocationMarker || !selectedCompanyLocation) return;
    companyLocationMarker.setTooltipContent(
        createCompanyLocationTooltip(selectedCompanyLocation.description)
    );
}

function setSelectedCompanyLocation(latitude, longitude, description)
{
    const point = [latitude, longitude];
    selectedCompanyLocation = { latitude, longitude, description };

    if (!companyLocationMarker) {
        companyLocationMarker = L.marker(point, { draggable: true }).addTo(companyLocationMap);
        companyLocationMarker.on("dragend", function() {
            const position = companyLocationMarker.getLatLng();
            setSelectedCompanyLocation(position.lat, position.lng, "Adjusted map pin");
        });
        companyLocationMarker.bindTooltip(
            createCompanyLocationTooltip(description),
            {
                className: "company-location-tooltip",
                direction: "top",
                offset: [0, -12],
                maxWidth: 340,
                minWidth: 180
            }
        );
    } else {
        companyLocationMarker.setLatLng(point);
        companyLocationMarker.setTooltipContent(
            createCompanyLocationTooltip(description)
        );
    }

    companyLocationConfirmButton.disabled = false;
    companyLocationResult.textContent = description;
}

function initializeCompanyLocationMap()
{
    if (!window.L) {
        throw new Error("The map service could not be loaded.");
    }
    if (companyLocationMap) return;

    companyLocationMap = L.map("companyLocationMap", { scrollWheelZoom: true })
        .setView([12.8797, 121.7740], 6);
    L.tileLayer("https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png", {
        maxZoom: 19,
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>'
    }).addTo(companyLocationMap);
    companyLocationMap.on("click", function(event) {
        setSelectedCompanyLocation(event.latlng.lat, event.latlng.lng, "Map pin selected");
    });
}

function openCompanyLocationOverlay()
{
    locationModalTrigger = findCompanyLocationButton;
    companyLocationOverlay.hidden = false;
    document.body.style.overflow = "hidden";
    window.requestAnimationFrame(function() {
        try {
            initializeCompanyLocationMap();
            companyLocationMap.invalidateSize();
        } catch (error) {
            companyLocationResult.textContent =
                "The map could not be loaded. Check your internet connection and try again.";
            console.error("Company location map initialization failed:", error);
        }
        closeCompanyLocationButton.focus();
    });
}

function closeCompanyLocationOverlay()
{
    companyLocationOverlay.hidden = true;
    document.body.style.overflow = "";
    if (locationModalTrigger) locationModalTrigger.focus();
}

function selectCompanyLocationCandidate(index)
{
    const result = companyLocationResults[index];
    if (!result) return;

    const latitude = Number(result.lat);
    const longitude = Number(result.lon);
    if (!Number.isFinite(latitude) || !Number.isFinite(longitude)) return;

    initializeCompanyLocationMap();
    companyLocationMap.setView([latitude, longitude], 17);
    setSelectedCompanyLocation(latitude, longitude, result.display_name || "Address match");
}

async function searchCompanyAddressWithNominatim(address)
{
    const searchUrl = new URL("https://nominatim.openstreetmap.org/search");
    searchUrl.search = new URLSearchParams({
        format: "jsonv2",
        addressdetails: "1",
        limit: "5",
        q: address
    }).toString();

    const response = await fetch(searchUrl.toString(), {
        headers: { "Accept-Language": "en" },
        cache: "no-store"
    });
    if (!response.ok) throw new Error("Nominatim returned HTTP " + response.status);

    const results = await response.json();
    if (!Array.isArray(results)) throw new Error("Nominatim returned an invalid response.");
    return results.filter(result =>
        Number.isFinite(Number(result.lat)) && Number.isFinite(Number(result.lon))
    );
}

async function searchCompanyAddressWithPhoton(address)
{
    const searchUrl = new URL("https://photon.komoot.io/api/");
    searchUrl.search = new URLSearchParams({
        q: address,
        limit: "5",
        lang: "en"
    }).toString();

    const response = await fetch(searchUrl.toString(), {
        headers: { "Accept-Language": "en" },
        cache: "no-store"
    });
    if (!response.ok) throw new Error("Photon returned HTTP " + response.status);

    const data = await response.json();
    if (!data || !Array.isArray(data.features)) {
        throw new Error("Photon returned an invalid response.");
    }

    return data.features.map(function(feature) {
        const coordinates = feature.geometry && feature.geometry.coordinates;
        const properties = feature.properties || {};
        const longitude = Array.isArray(coordinates) ? Number(coordinates[0]) : NaN;
        const latitude = Array.isArray(coordinates) ? Number(coordinates[1]) : NaN;
        const street = [properties.housenumber, properties.street].filter(Boolean).join(" ");
        const displayName = [
            properties.name,
            street,
            properties.postcode,
            properties.city || properties.locality,
            properties.state,
            properties.country
        ].filter(Boolean);

        return {
            lat: latitude,
            lon: longitude,
            display_name: [...new Set(displayName)].join(", ") || "Address match"
        };
    }).filter(result =>
        Number.isFinite(result.lat) &&
        Number.isFinite(result.lon) &&
        result.lat >= -90 &&
        result.lat <= 90 &&
        result.lon >= -180 &&
        result.lon <= 180
    );
}

async function findCompanyAddressOnMap()
{
    const companyName = companyNameInput.value.trim();
    const address = companyAddressInput.value.trim();
    if (!companyName) {
        companyNameInput.focus();
        companyNameInput.reportValidity();
        return;
    }
    if (!address) {
        companyAddressInput.focus();
        companyAddressInput.reportValidity();
        return;
    }

    const companyAndAddressQuery = companyName + ", " + address;
    isFindingCompanyLocation = true;
    findCompanyLocationButton.disabled = true;
    findCompanyLocationLabel.textContent = "Searching...";
    clearPendingCompanyLocation("Finding " + companyName + " at the entered address...");
    openCompanyLocationOverlay();

    try {
        const delay = Math.max(0, 1000 - (Date.now() - lastGeocodeRequestAt));
        if (delay > 0) await new Promise(resolve => window.setTimeout(resolve, delay));
        lastGeocodeRequestAt = Date.now();

        let results = [];
        let primarySearchFailed = false;
        let alternateSearchFailed = false;
        try {
            results = await searchCompanyAddressWithNominatim(companyAndAddressQuery);
        } catch (error) {
            primarySearchFailed = true;
            console.warn("Primary company address lookup failed; trying the alternate map search:", error);
        }

        if (results.length === 0) {
            try {
                results = await searchCompanyAddressWithPhoton(companyAndAddressQuery);
            } catch (error) {
                alternateSearchFailed = true;
                console.warn("Alternate company address lookup failed:", error);
            }
        }

        if (results.length === 0) {
            try {
                results = await searchCompanyAddressWithPhoton(address);
            } catch (error) {
                alternateSearchFailed = true;
                console.warn("Address-only fallback search failed:", error);
            }
        }

        if (
            companyNameInput.value.trim() !== companyName ||
            companyAddressInput.value.trim() !== address
        ) {
            companyLocationResult.textContent =
                "The company name or address changed while searching. Search again to confirm the correct location.";
            return;
        }

        if (results.length === 0) {
            companyLocationResult.textContent =
                primarySearchFailed && alternateSearchFailed
                    ? "Address search services are unavailable. Check your connection and try again, or pan and zoom the map to select the company location."
                    : "No matching company location was found. Check the company name and address, or pan and zoom the map and click the company location.";
            return;
        }

        initializeCompanyLocationMap();
        companyLocationResults = results.filter(result =>
            Number.isFinite(Number(result.lat)) && Number.isFinite(Number(result.lon))
        );
        if (companyLocationResults.length === 0) {
            companyLocationResult.textContent =
                "The address search returned no usable coordinates. Try a more complete address.";
            return;
        }

        companyLocationResults.forEach(function(result, index) {
            const option = document.createElement("option");
            option.value = String(index);
            option.textContent = result.display_name;
            companyLocationCandidates.appendChild(option);
        });
        companyLocationCandidates.hidden = companyLocationResults.length < 2;
        selectCompanyLocationCandidate(0);
        companyLocationMap.invalidateSize();
    } catch (error) {
        console.error("Company address lookup failed:", error);
        companyLocationResult.textContent =
            "Unable to search this address right now. Check your connection or try a more complete address.";
    } finally {
        isFindingCompanyLocation = false;
        if (locationConfirmedInput.value !== "1") {
            findCompanyLocationButton.disabled = false;
            findCompanyLocationLabel.textContent = "Find Company on Map";
        }
    }
}

findCompanyLocationButton.addEventListener("click", findCompanyAddressOnMap);
companyAddressInput.addEventListener("input", resetConfirmedCompanyLocation);
companyNameInput.addEventListener("input", resetConfirmedCompanyLocation);
[companyContactInput, companyContactPersonInput].forEach(function(input) {
    input.addEventListener("input", refreshCompanyLocationTooltip);
});
companyLocationCandidates.addEventListener("change", function() {
    selectCompanyLocationCandidate(Number(companyLocationCandidates.value));
});
companyLocationConfirmButton.addEventListener("click", function() {
    if (!selectedCompanyLocation) return;
    companyLatitudeInput.value = selectedCompanyLocation.latitude.toFixed(6);
    companyLongitudeInput.value = selectedCompanyLocation.longitude.toFixed(6);
    locationConfirmedInput.value = "1";
    locationConfirmation.textContent =
        "Company location confirmed: " + selectedCompanyLocation.description + ".";
    locationConfirmation.classList.add("is-confirmed");
    findCompanyLocationButton.disabled = true;
    findCompanyLocationLabel.textContent = "Location Confirmed";
    closeCompanyLocationOverlay();
});
closeCompanyLocationButton.addEventListener("click", closeCompanyLocationOverlay);
cancelCompanyLocationButton.addEventListener("click", closeCompanyLocationOverlay);
companyLocationOverlay.addEventListener("click", function(event) {
    if (event.target === companyLocationOverlay) closeCompanyLocationOverlay();
});
document.addEventListener("keydown", function(event) {
    if (event.key === "Escape" && !companyLocationOverlay.hidden) {
        closeCompanyLocationOverlay();
    }
});
companyRequestForm.addEventListener("submit", async function(event) {
    event.preventDefault();
    if (locationConfirmedInput.value !== "1") {
        showCompanyRequestMessage(
            "Find the company address on the map and confirm the pin before submitting.",
            true
        );
        findCompanyLocationButton.focus();
        return;
    }
    if (companyRequestSubmit.disabled) return;

    companyRequestSubmit.disabled = true;
    const originalLabel = companyRequestSubmit.textContent;
    companyRequestSubmit.textContent = "Submitting Request...";
    companyRequestMessage.classList.remove("is-visible", "is-error");

    try {
        const response = await fetch(companyRequestForm.action, {
            method: "POST",
            body: new FormData(companyRequestForm),
            headers: { "X-Requested-With": "XMLHttpRequest" },
            cache: "no-store"
        });
        const result = (await response.text()).trim();
        if (!response.ok || result !== "success") {
            throw new Error(result || "Unable to submit the company request.");
        }
        showCompanyRequestMessage(
            "Your company request was submitted successfully and is awaiting adviser review.",
            false
        );
        companyRequestSubmit.textContent = "Request Submitted";
    } catch (error) {
        showCompanyRequestMessage(
            error.message || "Unable to submit the company request. Please try again.",
            true
        );
        companyRequestSubmit.disabled = false;
        companyRequestSubmit.textContent = originalLabel;
    }
});

const companySearch = document.getElementById("companySearch");
const searchCompanyButton = document.getElementById("searchCompanyButton");
const departmentFilter = document.getElementById("departmentFilter");
const companyFilterStatus = document.getElementById("companyFilterStatus");
const noCompanyMatches = document.getElementById("noCompanyMatches");
const companyCardsContainer = document.querySelector(".cards");

function updateCompanyCards() {
    if (!companyCardsContainer) return;

    const searchTerm = (companySearch?.value || "").trim().toLocaleLowerCase();
    const selectedDepartment = (departmentFilter?.value || "").trim().toLocaleLowerCase();
    const cards = Array.from(companyCardsContainer.querySelectorAll(".card"));

    cards.sort((first, second) => {
        const firstName = first.dataset.companyName || "";
        const secondName = second.dataset.companyName || "";
        return firstName.localeCompare(secondName, undefined, {
            sensitivity: "base",
            numeric: true
        });
    });
    cards.forEach(card => companyCardsContainer.appendChild(card));

    let hasVisibleCard = false;
    cards.forEach(card => {
        const name = (card.dataset.companyName || "").toLocaleLowerCase();
        const department = card.dataset.companyDepartment || "";
        const address = (card.dataset.companyAddress || "").toLocaleLowerCase();
        const matchesSearch = !searchTerm ||
            name.includes(searchTerm) ||
            department.toLocaleLowerCase().includes(searchTerm) ||
            address.includes(searchTerm);
        const matchesDepartment = !selectedDepartment || department.trim().toLocaleLowerCase() === selectedDepartment;
        const visible = matchesSearch && matchesDepartment;

        card.hidden = !visible;
        if (visible) hasVisibleCard = true;
    });

    if (noCompanyMatches) {
        noCompanyMatches.hidden = hasVisibleCard;
    }
    if (companyFilterStatus) {
        const matchingCount = cards.filter(card => !card.hidden).length;
        companyFilterStatus.textContent = matchingCount === 0
            ? "No companies match the current search and department filter."
            : `${matchingCount} matching ${matchingCount === 1 ? "company" : "companies"}.`;
    }
}

companySearch?.addEventListener("input", updateCompanyCards);
searchCompanyButton?.addEventListener("click", () => {
    updateCompanyCards();
    companySearch?.focus();
});
departmentFilter?.addEventListener("change", updateCompanyCards);
updateCompanyCards();

/* =========================================================
   APPLY DEPLOYMENT
========================================================= */

function apply(btn)
{
    if (!<?= json_encode($documentsApproved) ?>) {
        alert("Company selection unlocks after an administrator approves your required documents.");
        return;
    }

    if (btn.disabled) {
        return;
    }


    const card =
        btn.closest(".card");


    const status =
        card.querySelector(
            ".status"
        );


    const company = btn.dataset.company || "";
    const department = btn.dataset.department || "";
    const latitude = btn.dataset.latitude || "";
    const longitude = btn.dataset.longitude || "";
    if (!company || !department || !latitude || !longitude) {
        alert("This company is missing required details. Please contact an administrator.");
        return;
    }


    /* TEMPORARY UI */

    const originalText =
        btn.innerText;

    btn.disabled = true;

    btn.innerText =
        "Submitting...";


    fetch(
        "save_deployment.php",
        {

            method: "POST",

            headers: {

                "Content-Type":
                    "application/x-www-form-urlencoded"

            },

            body:
                "company_name="
                + encodeURIComponent(company)

                + "&department="
                + encodeURIComponent(department)

                + "&latitude="
                + encodeURIComponent(latitude)

                + "&longitude="
                + encodeURIComponent(longitude)

        }
    )

    .then(response => {

        return response.text();

    })

    .then(data => {

        if (
            data.trim()
            ===
            "success"
        ) {

            status.innerText =
                "Applied";


            status.className =
                "status pending";


            btn.disabled = true;

            btn.innerText =
                "Pending...";

        } else {

            btn.disabled = false;

            btn.innerText =
                originalText;

            alert(data);

        }

    })

    .catch(error => {

        console.error(error);

        btn.disabled = false;

        btn.innerText =
            originalText;

        alert(
            "Unable to submit deployment request. Please try again."
        );

    });

}


/* =========================================================
   DOCUMENT COMPLETION CHECK
========================================================= */

(async function()
{

    const studentId =
        <?= json_encode($student_id) ?>;


    const cards =
        Array.from(
            document.querySelectorAll(".card")
        );

    const approvedCompany =
        <?= json_encode($isApproved) ?>;

    const currentDeploymentStatus =
        <?= json_encode(strtolower(trim($currentStatus))) ?>;

    if (cards.length === 0) {
        return;
    }

    if (!studentId) {

        console.warn(
            "Deployment: No student ID."
        );

        return;

    }


    function enableApplyButtonsWhenReady()
    {
        if (currentDeploymentStatus === "pending") {
            cards.forEach(card => {
                const btn = card.querySelector(".btn");

                if (btn) {
                    btn.disabled = true;
                    btn.setAttribute("aria-disabled", "true");
                    btn.onclick = null;
                }
            });

            return;
        }

        if (approvedCompany) {
            cards.forEach(card => {
                const btn = card.querySelector(".btn");

                if (btn) {
                    btn.disabled = true;
                    btn.setAttribute("aria-disabled", "true");
                    btn.onclick = null;
                }
            });

            return;
        }

        cards.forEach(card =>
        {

            const btn =
                card.querySelector(".btn");


            const statusEl =
                card.querySelector(".status");


            if (!btn || !statusEl) {
                return;
            }


            /*
             * Do not enable approved
             * or pending applications.
             */

            if (
                statusEl.classList.contains(
                    "pending"
                )
                ||
                statusEl.classList.contains(
                    "approved"
                )
                ||
                statusEl.classList.contains(
                    "locked"
                )
            ) {

                return;

            }


            btn.dataset.applyAction =
                "true";


            btn.onclick =
                function()
                {

                    if (btn.disabled) {
                        return;
                    }


                    apply(btn);

                };


            btn.disabled = false;

        });

    }


    async function fetchServer()
    {

        try {

            const url =
                "check_documents.php?student_id="
                +
                encodeURIComponent(
                    studentId
                );


            const response =
                await fetch(
                    url,
                    {
                        credentials:
                            "same-origin",

                        cache:
                            "no-store"
                    }
                );


            if (!response.ok) {

                console.warn(
                    "check_documents returned:",
                    response.status
                );

                return null;

            }


            return await response.json();

        }

        catch (error) {

            console.error(
                "Document check error:",
                error
            );

            return null;

        }

    }


    const data =
        await fetchServer();


    /*
     * If server unavailable,
     * check localStorage.
     */

    if (!data)
    {

        const allLocal =
            [
                "reg_form",
                "cv",
                "mou",
                "endorsement"
            ]
            .every(key =>
            {

                try {

                    return !!localStorage.getItem(
                        studentId + "_" + key
                    );

                }

                catch (error) {

                    return false;

                }

            });


        if (allLocal) {

            enableApplyButtonsWhenReady();

        }


        return;

    }


    /*
     * Documents are complete.
     */

    if (
        data.success
        &&
        data.documents_complete === true
    )
    {

        Object.entries(
            data.uploaded || {}
        )
        .forEach(
            ([field, path]) =>
            {

                if (
                    path
                    &&
                    path.trim() !== ""
                )
                {

                    const base =
                        path
                        .split("/")
                        .pop();


                    try {

                        localStorage.setItem(
                            studentId
                            + "_"
                            + field,
                            base
                        );

                    }

                    catch (error) {}

                }

            }
        );


        enableApplyButtonsWhenReady();

    }

    else
    {

        console.log(
            "Documents are incomplete."
        );

    }


    /*
     * Check again after 1.2 seconds.
     */

    setTimeout(
        async function()
        {

            const later =
                await fetchServer();


            if (
                later
                &&
                later.success
                &&
                later.documents_complete
            )
            {

                enableApplyButtonsWhenReady();

            }

        },
        1200
    );

})();


/* =========================================================
   INITIAL LOCATION UPDATE
========================================================= */

if (
    navigator.geolocation
)
{

    navigator.geolocation.getCurrentPosition(

        function(position)
        {

            const lat =
                position.coords.latitude;


            const lng =
                position.coords.longitude;


            fetch(
                "update_location.php",
                {

                    method: "POST",

                    headers: {

                        "Content-Type":
                            "application/x-www-form-urlencoded"

                    },

                    body:
                        "latitude="
                        +
                        encodeURIComponent(lat)

                        +
                        "&longitude="
                        +
                        encodeURIComponent(lng)

                }
            )

            .catch(error =>
            {

                console.warn(
                    "Location update failed:",
                    error
                );

            });

        },

        function(error)
        {

            console.warn(
                "Geolocation permission/error:",
                error.message
            );

        }

    );

}


/* =========================================================
   STUDENT ID
========================================================= */

let student_id =
    <?= json_encode($student_id) ?>;

</script>


</body>
</html>