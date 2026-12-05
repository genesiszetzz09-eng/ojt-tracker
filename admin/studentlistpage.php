<?php
session_start();
include __DIR__ . "/../db_connect.php";
require_once __DIR__ . '/../admin_access.php';

// =========================================================
// ADMIN SESSION CHECK
// =========================================================
if (!isset($_SESSION['admin'])) {
    header("Location: ../main_login.php");
    exit();
}

enforceSippCoordinatorPageAccess();
if (empty($_SESSION['document_review_csrf_token'])) {
    $_SESSION['document_review_csrf_token'] = bin2hex(random_bytes(32));
}
if (empty($_SESSION['program_csrf_token'])) {
    $_SESSION['program_csrf_token'] = bin2hex(random_bytes(32));
}

function isStudentDocumentsComplete($value): bool
{
    return $value === 1 ||
        $value === '1' ||
        $value === true ||
        in_array(strtolower(trim((string)$value)), ['complete', 'completed'], true);
}

$summaryCountsUnavailable = false;
$deployedStudentCount = 0;

// =========================================================
// GET STUDENTS FROM MONGODB
// =========================================================
try {

    $studentsColl = $conn->selectCollection('students');
    $studentFilter = currentAdminStudentScopeFilter();

    // Newest registered student first
    $cursor = $studentsColl->find(
        $studentFilter,
        [
            'sort' => ['_id' => -1]
        ]
    );
    try {
        $totalStudentCount = $studentsColl->countDocuments($studentFilter);
        $completeDocumentsFilter = [
            '$or' => [
                ['documents_complete' => ['$in' => [1, '1', true]]],
                ['documents_complete' => ['$regex' => '^(complete|completed)$', '$options' => 'i']]
            ]
        ];
        $completeDocumentsQuery = $studentFilter === []
            ? $completeDocumentsFilter
            : ['$and' => [$studentFilter, $completeDocumentsFilter]];
        $completeDocumentsCount = $studentsColl->countDocuments($completeDocumentsQuery);
        $deployedStudentFilter = [
            '$or' => [
                ['ojt_status' => ['$regex' => '^deployed$', '$options' => 'i']],
                ['deployment_status' => ['$regex' => '^deployed$', '$options' => 'i']],
                ['status' => ['$regex' => '^deployed$', '$options' => 'i']]
            ]
        ];
        $deployedStudentQuery = $studentFilter === []
            ? $deployedStudentFilter
            : ['$and' => [$studentFilter, $deployedStudentFilter]];
        $deployedStudentCount = $studentsColl->countDocuments($deployedStudentQuery);
    } catch (Throwable $countError) {
        error_log("Student List Summary Count Error: " . $countError->getMessage());
        $totalStudentCount = 0;
        $completeDocumentsCount = 0;
        $deployedStudentCount = 0;
        $summaryCountsUnavailable = true;
    }

} catch (Throwable $e) {

    error_log("Student List DB Error: " . $e->getMessage());

    $cursor = [];
    $totalStudentCount = 0;
    $completeDocumentsCount = 0;
    $deployedStudentCount = 0;
    $summaryCountsUnavailable = true;
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Student List</title>

<link
    rel="stylesheet"
    href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css"
>

<style>

/* =========================================================
   GENERAL
========================================================= */

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
    font-family: Inter, system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif;
}

body {
    min-height: 100vh;
    background: linear-gradient(135deg, #eef8ef, #f7fbf8, #edf7ef);
    color: #0f172a;
}

.main {
    width: calc(100% - 260px);
    margin-left: 260px;
    padding: 25px 30px;
}

.header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 20px;
    margin-bottom: 22px;
    padding: 22px 25px;
    border-radius: 18px;
    background: #fff;
    box-shadow: 0 8px 25px rgba(20, 82, 20, 0.08);
}

.header-left h1 {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 5px;
    color: #145214;
    font-size: 25px;
    font-weight: 800;
}

.header-left p {
    color: #64748b;
    font-size: 14px;
}

.container {
    padding: 0;
}


/* =========================================================
   TABLE CARD
========================================================= */

.table-card {
    background: white;

    padding: 25px;

    border-radius: 18px;

    box-shadow: 0 8px 20px rgba(0, 0, 0, 0.08);

    overflow: hidden;
}

.student-summary-cards {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 14px;
    margin-bottom: 22px;
}

.summary-card {
    display: flex;
    align-items: center;
    gap: 14px;
    min-width: 0;
    padding: 17px 19px;
    border: 1px solid #dceadc;
    border-radius: 14px;
    color: #145214;
    background: linear-gradient(135deg, #fff, #f3fbf3);
    box-shadow: 0 4px 13px rgba(20, 82, 20, 0.06);
    text-align: left;
    cursor: default;
    transition: border-color 0.2s ease, box-shadow 0.2s ease, transform 0.2s ease;
}

.summary-card:hover {
    border-color: #39b54a;
    box-shadow: 0 8px 20px rgba(20, 82, 20, 0.13);
    transform: translateY(-2px);
}

.summary-card-icon {
    display: grid;
    width: 44px;
    height: 44px;
    flex: 0 0 auto;
    place-items: center;
    border-radius: 12px;
    color: #fff;
    background: linear-gradient(135deg, #145214, #39b54a);
    font-size: 17px;
}

.summary-card-copy {
    display: grid;
    gap: 4px;
    min-width: 0;
}

.summary-card-copy strong {
    color: #145214;
    font-size: 13px;
    font-weight: 800;
}

.summary-card-copy span {
    color: #1e293b;
    font-size: 23px;
    font-weight: 800;
    line-height: 1;
}

.summary-card-copy small {
    color: #64748b;
    font-size: 11px;
}


/* =========================================================
   TITLE AREA
========================================================= */

.title-area {

    display: flex;

    justify-content: space-between;

    align-items: flex-start;

    gap: 30px;

    margin-bottom: 20px;
}

/* =========================================================
   SEARCH SECTION
   SEARCH BAR + INFORMATION UNDER IT
========================================================= */

.search-section {

    flex: 1;
    width: auto;
    max-width: 100%;
    min-width: 0;
    display: flex;
    flex-direction: column;
    align-items: stretch;
}

.search-toolbar {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: nowrap;
}

.search-input-group {
    display: flex;
    align-items: center;
    gap: 8px;
    flex: 1 1 300px;
    width: auto;
    max-width: 100%;
    min-width: 232px;
}

.search-container {
    flex: 1;
    position: relative;
    min-width: 180px;
}


/* =========================================================
   SEARCH INPUT
========================================================= */

#studentSearch {

    width: 100%;

    padding: 13px 45px 13px 15px;

    border: 2px solid #e0e0e0;

    border-radius: 12px;

    outline: none;

    font-size: 14px;

    background: #f9faf9;

    transition: all 0.3s ease;
}

#studentSearch:focus {

    border-color: #145214;

    background: white;

    box-shadow:
        0 0 0 4px rgba(20, 82, 20, 0.10);
}

#studentSearch:hover {
    border-color: #a9c8a9;
}

#studentSearch:focus:hover {
    border-color: #145214;
}

/* =========================================================
   PLACEHOLDER
========================================================= */

#studentSearch::placeholder {
    color: #999;
}


/* =========================================================
   CLEAR BUTTON
========================================================= */

.clear-search {

    position: absolute;

    right: 12px;

    top: 50%;

    transform: translateY(-50%);

    width: 27px;

    height: 27px;

    border: none;

    border-radius: 50%;

    background: #ddd;

    color: #555;

    cursor: pointer;

    display: none;

    align-items: center;

    justify-content: center;

    transition: all 0.2s ease;
}

.clear-search:hover {

    background: #bbb;

    color: #222;
}


.student-filters {
    display: flex;
    align-items: center;
    gap: 6px;
    flex: 0 0 294px;
    width: 294px;
    min-width: 294px;
    flex-wrap: nowrap;
}

.academic-filter {
    min-width: 44px;
}

.student-filters .filter-button,
.student-filters .sort-button {
    width: 44px;
    flex: 0 0 44px;
    min-width: 44px;
    max-width: 44px;
}

.student-filters .sort-button {
    padding: 0;
}

.filter-button {
    position: relative;
    display: flex;
    align-items: center;
    min-width: 112px;
    max-width: 170px;
    height: 44px;
    border: 1px solid #d5e4d5;
    border-radius: 10px;
    color: #145214;
    background: #f7fbf7;
    transition: border-color 0.2s ease, box-shadow 0.2s ease, background 0.2s ease;
}

.filter-button:hover {
    border-color: #9abb9a;
    background: #fff;
}

.filter-button:focus-within {
    border-color: #1f7a1f;
    background: #fff;
    box-shadow: 0 0 0 3px rgba(20, 82, 20, 0.1);
}

.filter-button.is-active {
    border-color: #1f7a1f;
    background: #eaf7ea;
    box-shadow: inset 0 0 0 1px rgba(31, 122, 31, .18);
}

.filter-button .filter-icon {
    position: absolute;
    left: 8px;
    z-index: 1;
    color: #145214;
    font-size: 12px;
    pointer-events: none;
}

.filter-button .filter-arrow {
    position: absolute;
    right: 6px;
    color: #64748b;
    font-size: 8px;
    pointer-events: none;
}

.filter-button select {
    position: relative;
    z-index: 2;
    width: 100%;
    min-width: 0;
    height: 100%;
    padding: 0;
    border: 0;
    outline: 0;
    appearance: none;
    color: transparent;
    background: transparent;
    font-size: 0;
    font-weight: 700;
    cursor: pointer;
}

.filter-button select option {
    color: #244524;
    font-size: 12px;
}

.sort-button {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 0;
    min-width: 44px;
    height: 44px;
    padding: 0;
    border: 1px solid #cfe2cf;
    border-radius: 10px;
    color: #145214;
    background: #eaf7ea;
    font-size: 11px;
    font-weight: 800;
    white-space: nowrap;
    cursor: pointer;
    transition: background 0.2s ease, transform 0.2s ease, box-shadow 0.2s ease;
}

.sort-button span {
    display: none;
}

.search-submit-button {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 44px;
    min-width: 44px;
    height: 44px;
    padding: 0;
    border: 1px solid #cfe2cf;
    border-radius: 10px;
    color: #145214;
    background: #eaf7ea;
    font-size: 14px;
    cursor: pointer;
    transition: background 0.2s ease, transform 0.2s ease, box-shadow 0.2s ease;
}

.sort-button:hover,
.sort-button[aria-pressed="true"],
.search-submit-button:hover,
.search-submit-button:active {
    background: #d9f0d9;
    box-shadow: 0 3px 10px rgba(20, 82, 20, 0.12);
    transform: translateY(-1px);
}

.sort-button:focus-visible,
.search-submit-button:focus-visible {
    outline: 2px solid #145214;
    outline-offset: 2px;
}

.bulk-student-download {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 18px;
    margin: 0 0 18px;
    padding: 16px 18px;
    border: 1px solid #dceadc;
    border-radius: 14px;
    background: linear-gradient(135deg, #fff, #f3fbf3);
    box-shadow: 0 4px 13px rgba(20, 82, 20, 0.06);
}

.bulk-student-download-copy {
    min-width: 0;
}

.bulk-student-download-copy strong {
    display: block;
    margin-bottom: 5px;
    color: #145214;
    font-size: 15px;
}

.bulk-student-download-copy p {
    color: #64748b;
    font-size: 13px;
    line-height: 1.5;
}

.bulk-student-download-feedback {
    min-height: 1.25em;
    margin-top: 5px;
    color: #166534 !important;
    font-size: 12px !important;
}

.bulk-student-download-feedback.error {
    color: #b91c1c !important;
}

.bulk-student-download-button {
    display: inline-flex;
    flex: 0 0 auto;
    align-items: center;
    justify-content: center;
    gap: 9px;
    min-height: 44px;
    padding: 0 17px;
    border: 0;
    border-radius: 10px;
    color: #fff;
    background: linear-gradient(135deg, #145214, #1f7a1f);
    box-shadow: 0 5px 12px rgba(20, 82, 20, 0.18);
    font-size: 13px;
    font-weight: 800;
    cursor: pointer;
    transition: transform 0.2s ease, box-shadow 0.2s ease, opacity 0.2s ease;
}

.bulk-student-download-button:hover:not(:disabled) {
    transform: translateY(-2px);
    box-shadow: 0 8px 17px rgba(20, 82, 20, 0.25);
}

.bulk-student-download-button:focus-visible {
    outline: 3px solid rgba(57, 181, 74, 0.4);
    outline-offset: 3px;
}

.bulk-student-download-button:disabled {
    opacity: 0.55;
    cursor: not-allowed;
    box-shadow: none;
}


/* =========================================================
   TABLE
========================================================= */

#studentTable {

    width: 100%;

    border-collapse: separate;

    border-spacing: 0;

    min-width: 1350px;

    table-layout: fixed;

    overflow: hidden;

    border-radius: 14px;
}

.table-scroll {
    width: 100%;
    max-width: 100%;
    overflow-x: auto;
    overflow-y: hidden;
    overscroll-behavior-x: contain;
    border-radius: 14px;
    scrollbar-color: #7aaa7a #eaf3ea;
    scrollbar-width: thin;
}

.table-scroll:focus-visible {
    outline: 2px solid #145214;
    outline-offset: 3px;
}

.table-scroll::-webkit-scrollbar {
    height: 10px;
}

.table-scroll::-webkit-scrollbar-track {
    border-radius: 999px;
    background: #eaf3ea;
}

.table-scroll::-webkit-scrollbar-thumb {
    border: 2px solid #eaf3ea;
    border-radius: 999px;
    background: #7aaa7a;
}

.table-scroll::-webkit-scrollbar-thumb:hover {
    background: #397c39;
}


/* =========================================================
   TABLE HEADER
========================================================= */

th {

    background: linear-gradient(135deg, #145214, #1f7a1f);

    color: white;

    padding: 12px 8px;

    font-size: 11px;

    font-weight: 800;

    text-align: center;

    white-space: normal;

    line-height: 1.3;

    text-transform: uppercase;

    border-bottom: 2px solid #39b54a;

    overflow-wrap: break-word;
    word-break: normal;
}


/* =========================================================
   TABLE DATA
========================================================= */

td {

    padding: 12px 9px;

    border-bottom: 1px solid #e8f0e8;

    text-align: center;

    font-size: 13px;
    line-height: 1.4;

    color: #333;

    transition: background-color 0.18s ease, color 0.18s ease;

    vertical-align: middle;
    overflow-wrap: break-word;
    word-break: normal;
}

#studentTable td:nth-child(-n+6) {
    text-align: left;
}

#studentTable td:nth-child(3) {
    overflow-wrap: anywhere;
}

.status-chip {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 5px;
    max-width: 100%;
    min-height: 30px;
    padding: 5px 8px;
    border: 1px solid transparent;
    border-radius: 999px;
    font-size: 10px;
    font-weight: 800;
    line-height: 1.2;
    text-align: center;
    white-space: normal;
}

button.status-chip {
    cursor: pointer;
    transition: transform 0.18s ease, box-shadow 0.18s ease;
}

button.status-chip:hover {
    box-shadow: 0 3px 9px rgba(15, 23, 42, 0.12);
    transform: translateY(-1px);
}

button.status-chip[aria-pressed="true"] {
    box-shadow: 0 0 0 2px rgba(20, 82, 20, 0.24);
}

button.status-chip:focus-visible {
    outline: 2px solid #145214;
    outline-offset: 2px;
}

.status-chip.complete,
.status-chip.approved {
    border-color: #bbf7d0;
    color: #166534;
    background: #dcfce7;
}

.status-chip.deployed {
    border-color: #bbf7d0;
    color: #166534;
    background: #dcfce7;
}

.status-chip.deployment-pending {
    border-color: #fde68a;
    color: #854d0e;
    background: #fef3c7;
}

.status-chip.incomplete,
.status-chip.rejected {
    border-color: #fecaca;
    color: #991b1b;
    background: #fee2e2;
}

.status-chip.pending {
    border-color: #fde68a;
    color: #854d0e;
    background: #fef3c7;
}

#studentTable th:nth-child(1),
#studentTable td:nth-child(1) { width: 11%; }
#studentTable th:nth-child(2),
#studentTable td:nth-child(2) { width: 12%; }
#studentTable th:nth-child(3),
#studentTable td:nth-child(3) { width: 13%; }
#studentTable th:nth-child(4),
#studentTable td:nth-child(4) { width: 15%; }
#studentTable th:nth-child(5),
#studentTable td:nth-child(5) { width: 10%; }
#studentTable th:nth-child(6),
#studentTable td:nth-child(6) { width: 7%; }
#studentTable th:nth-child(7),
#studentTable td:nth-child(7) { width: 8%; }
#studentTable th:nth-child(8),
#studentTable td:nth-child(8) { width: 9%; }
#studentTable th:nth-child(9),
#studentTable td:nth-child(9) { width: 8%; }
#studentTable th:nth-child(10),
#studentTable td:nth-child(10) { width: 7%; }


/* =========================================================
   TABLE ROW
========================================================= */

.student-row {

    transition: background-color 0.18s ease;
}

.student-row:nth-child(even) {

    background: #f8fbf8;
}

.student-row:hover {

    background: #eaf7ea;
}

.student-row:hover td:first-child,
.student-row:focus-within td:first-child {

    box-shadow: inset 4px 0 #39b54a;
}

.student-row:focus-within {

    background: #eaf7ea;
}


/* =========================================================
   VIEW BUTTON
========================================================= */

.view-btn {

    display: inline-flex;

    align-items: center;

    justify-content: center;

    gap: 7px;

    width: 100%;
    min-width: 0;
    max-width: 82px;

    height: 38px;

    padding: 0 6px;

    border: 1px solid #145214;

    background: linear-gradient(135deg, #145214, #1f7a1f);

    color: white;

    border-radius: 8px;

    box-shadow: 0 3px 8px rgba(20, 82, 20, 0.18);

    transition: background 0.2s ease, box-shadow 0.2s ease, transform 0.2s ease;

    font-size: 13px;

    font-weight: 700;

    cursor: pointer;
}

.view-btn i {

    transition: transform 0.2s ease;
}

.view-btn:hover {

    background: linear-gradient(135deg, #1f7a1f, #39b54a);

    box-shadow: 0 7px 16px rgba(20, 82, 20, 0.26);

    transform: translateY(-2px);
}

.view-btn:hover i {

    transform: scale(1.12);
}

.view-btn:focus-visible {

    outline: 3px solid rgba(57, 181, 74, 0.4);

    outline-offset: 3px;
}

.view-btn:active {

    box-shadow: 0 2px 5px rgba(20, 82, 20, 0.2);

    transform: translateY(0) scale(0.98);
}

@media (prefers-reduced-motion: reduce) {

    td,
    .student-row,
    .view-btn,
    .view-btn i,
    .summary-card,
    button.status-chip {

        transition: none;
    }
}

/* =========================================================
   STUDENT DETAILS AND DOCUMENT REVIEW
========================================================= */

.student-detail-overlay[hidden] {
    display: none;
}

.student-detail-overlay {
    position: fixed;
    inset: 0;
    z-index: 3000;
    display: grid;
    place-items: center;
    padding: 20px;
    background: rgba(15, 23, 42, 0.62);
    backdrop-filter: blur(4px);
}

.student-detail-panel {
    width: min(940px, 100%);
    max-height: min(90vh, 900px);
    overflow-x: hidden;
    overflow-y: auto;
    border: 1px solid #dce8dc;
    border-radius: 18px;
    background: #fff;
    box-shadow: 0 24px 70px rgba(15, 23, 42, 0.28);
}

.student-detail-header {
    position: sticky;
    top: 0;
    z-index: 1;
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 16px;
    padding: 20px 24px;
    border-bottom: 1px solid #e6eee6;
    background: #fff;
}

.student-detail-header h2 {
    color: #145214;
    font-size: 21px;
}

.student-detail-header p {
    margin-top: 4px;
    color: #64748b;
    font-size: 13px;
}

.detail-close-button {
    display: inline-grid;
    width: 38px;
    height: 38px;
    flex: 0 0 auto;
    place-items: center;
    border: 1px solid #d7e3d7;
    border-radius: 10px;
    color: #475569;
    background: #f8faf8;
    cursor: pointer;
    transition: background 0.2s ease, color 0.2s ease, transform 0.2s ease;
}

.detail-close-button:hover {
    color: #145214;
    background: #eaf7ea;
    transform: rotate(4deg);
}

.student-detail-content {
    display: grid;
    gap: 20px;
    padding: 22px 24px 26px;
}

.detail-section h3 {
    margin-bottom: 12px;
    color: #145214;
    font-size: 15px;
}

.student-info-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
}

.student-info-item {
    min-width: 0;
    padding: 11px 12px;
    border: 1px solid #e5eee5;
    border-radius: 10px;
    background: #f9fcf9;
}

.student-info-item span {
    display: block;
    margin-bottom: 4px;
    color: #64748b;
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
}

.student-info-item strong {
    display: block;
    overflow-wrap: anywhere;
    color: #1e293b;
    font-size: 13px;
    font-weight: 600;
}

.document-review-summary {
    padding: 11px 13px;
    border-radius: 10px;
    color: #145214;
    background: #eff8ef;
    font-size: 13px;
    line-height: 1.5;
}

.document-review-summary[data-status="rejected"] {
    color: #991b1b;
    background: #fef2f2;
}

.document-review-summary[data-status="pending"] {
    color: #854d0e;
    background: #fffbeb;
}

.document-review-list {
    display: grid;
    gap: 10px;
}

.document-review-card {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
    padding: 12px;
    border: 1px solid #e2e8f0;
    border-radius: 12px;
    background: #fff;
    transition: border-color 0.2s ease, box-shadow 0.2s ease, transform 0.2s ease;
}

.document-review-card:hover {
    border-color: #b7d8b7;
    box-shadow: 0 5px 16px rgba(20, 82, 20, 0.08);
    transform: translateY(-1px);
}

.document-review-name {
    min-width: 0;
}

.document-review-name strong {
    display: block;
    overflow-wrap: anywhere;
    color: #1e293b;
    font-size: 13px;
}

.document-review-name span {
    display: inline-block;
    margin-top: 5px;
    padding: 3px 8px;
    border-radius: 999px;
    color: #475569;
    background: #f1f5f9;
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
}

.document-review-name span[data-status="approved"] {
    color: #166534;
    background: #dcfce7;
}

.document-review-name span[data-status="disapproved"],
.document-review-name span[data-status="rejected"] {
    color: #991b1b;
    background: #fee2e2;
}

.document-review-actions {
    display: flex;
    flex: 0 0 auto;
    align-items: center;
    gap: 6px;
}

.document-action-button {
    display: inline-grid;
    width: 34px;
    height: 34px;
    place-items: center;
    border: 1px solid #dbe5db;
    border-radius: 9px;
    color: #145214;
    background: #f8fcf8;
    cursor: pointer;
    transition: color 0.2s ease, background 0.2s ease, transform 0.2s ease;
}

.document-action-button:hover:not(:disabled) {
    color: #fff;
    background: #1f7a1f;
    transform: translateY(-1px);
}

.document-action-button.approve:hover:not(:disabled) {
    border-color: #15803d;
    background: #15803d;
}

.document-action-button.reject:hover:not(:disabled) {
    border-color: #b91c1c;
    background: #b91c1c;
}

.document-action-button:focus-visible {
    outline: 3px solid rgba(57, 181, 74, 0.35);
    outline-offset: 2px;
}

.document-action-button:disabled {
    opacity: 0.45;
    cursor: not-allowed;
}

.document-list-empty {
    padding: 18px;
    border: 1px dashed #cbd5e1;
    border-radius: 10px;
    color: #64748b;
    text-align: center;
    font-size: 13px;
}

.document-review-message {
    min-height: 18px;
    color: #145214;
    font-size: 13px;
}

.document-review-message[data-error="true"] {
    color: #b91c1c;
}

@media (max-width: 600px) {
    .student-detail-overlay {
        padding: 8px;
    }

    .bulk-student-download {
        align-items: stretch;
        flex-direction: column;
        gap: 12px;
        padding: 15px;
    }

    .bulk-student-download-button {
        width: 100%;
    }

    .student-detail-panel {
        max-height: 94vh;
        border-radius: 14px;
    }

    .student-detail-header,
    .student-detail-content {
        padding-right: 15px;
        padding-left: 15px;
    }

    .student-info-grid {
        grid-template-columns: 1fr;
    }

    .document-review-card {
        align-items: flex-start;
        flex-direction: column;
    }

    .document-review-actions {
        align-self: flex-end;
    }
}


/* =========================================================
   NO STUDENTS
========================================================= */

.no-students {

    padding: 30px;

    text-align: center;

    color: #777;

    font-size: 16px;
}


/* =========================================================
   NO SEARCH RESULTS
========================================================= */

.no-results {

    display: none;

    padding: 40px 20px;

    text-align: center;

    color: #777;
}

.no-results i {

    font-size: 40px;

    color: #bbb;

    margin-bottom: 12px;
}

.no-results h3 {

    color: #555;

    margin-bottom: 5px;
}

.no-results p {

    font-size: 14px;

    color: #999;
}


/* =========================================================
   RESPONSIVE
========================================================= */

@media (max-width: 1100px) {
    .title-area {
        flex-direction: column;
        gap: 14px;
    }

    .search-section {
        width: 100%;
    }
}

@media (max-width: 800px) {
    .search-toolbar {
        align-items: stretch;
        flex-direction: column;
    }

    .search-input-group {
        width: 100%;
        flex: 1 1 auto;
        max-width: 100%;
        min-width: 0;
    }

    .search-container {
        width: 100%;
        min-width: 0;
    }

    .student-filters {
        display: flex;
        flex: 1 1 auto;
        width: 100%;
        min-width: 0;
        flex-wrap: wrap;
    }

    .student-filters .filter-button,
    .student-filters .sort-button {
        width: auto;
    }

    .filter-button {
        max-width: 170px;
    }

    .sort-button {
        max-width: 170px;
    }
}

@media (max-width: 768px) {

    .header {

        flex-direction: column;

        align-items: flex-start;

        gap: 12px;
    }

    .header-left h1 {

        font-size: 24px;
    }

    .table-card {

        padding: 18px;

        border-radius: 14px;
    }

    .title-area {

        flex-direction: column;

        align-items: stretch;

        gap: 15px;
    }

    .search-section {

        width: 100%;
    }

}

@media (min-width: 1001px) and (max-width: 1300px) {
    .student-filters {
        flex: 0 0 294px;
        width: 294px;
        min-width: 294px;
    }
}

@media (min-width: 801px) and (max-width: 1000px) {
    .search-toolbar {
        align-items: center;
        flex-direction: row;
        flex-wrap: wrap;
    }

    .student-filters {
        flex: 0 0 294px;
        width: 294px;
        min-width: 294px;
    }
}

@media (max-width: 800px) {
    .search-toolbar {
        flex-direction: column;
    }

    .student-filters {
        width: 100%;
        flex: 1 1 auto;
    }

    .main {
        width: 100%;
        margin-left: 0;
        padding: 18px;
    }
}


/* =========================================================
   SMALL MOBILE
========================================================= */

@media (max-width: 480px) {

    .main {
        padding: 12px;
    }

    .student-summary-cards {
        grid-template-columns: 1fr;
        gap: 10px;
        margin-bottom: 16px;
    }

    .summary-card {
        padding: 14px;
    }

    .header {

        padding: 18px;
    }

    .header-left h1 {

        font-size: 21px;
    }

    .table-card {

        padding: 15px;
    }

}

</style>

</head>


<body>

<?php include __DIR__ . '/admin_sidebar.php'; ?>

<main class="main">

    <header class="header">
        <div class="header-left">
            <h1>
                <i class="fa-solid fa-users" aria-hidden="true"></i>
                Student List
            </h1>
            <p>Search, filter, and manage registered students.</p>
        </div>
    </header>

    <section class="student-summary-cards" aria-label="Student summaries">
        <article class="summary-card">
            <span class="summary-card-icon"><i class="fa-solid fa-users" aria-hidden="true"></i></span>
            <span class="summary-card-copy">
                <strong>Total Students</strong>
                <span><?= $summaryCountsUnavailable ? '—' : number_format($totalStudentCount) ?></span>
                <small><?= $summaryCountsUnavailable ? 'Count unavailable' : 'All students in your scope' ?></small>
            </span>
        </article>
        <article class="summary-card">
            <span class="summary-card-icon"><i class="fa-solid fa-briefcase" aria-hidden="true"></i></span>
            <span class="summary-card-copy">
                <strong>Deployed Student</strong>
                <span><?= $summaryCountsUnavailable ? '—' : number_format($deployedStudentCount) ?></span>
                <small><?= $summaryCountsUnavailable ? 'Count unavailable' : 'Students currently deployed' ?></small>
            </span>
        </article>
        <article class="summary-card">
            <span class="summary-card-icon"><i class="fa-solid fa-file-circle-check" aria-hidden="true"></i></span>
            <span class="summary-card-copy">
                <strong>Complete Documents</strong>
                <span><?= $summaryCountsUnavailable ? '—' : number_format($completeDocumentsCount) ?></span>
                <small><?= $summaryCountsUnavailable ? 'Count unavailable' : 'Students with complete submissions' ?></small>
            </span>
        </article>
    </section>

    <div class="container">

    <div class="table-card">

        <!-- =================================================
             TITLE + SEARCH SECTION
        ================================================== -->

        <div class="title-area">


            <!-- TITLE -->

            <!-- =================================================
                 SEARCH SECTION
            ================================================== -->

            <div class="search-section">
                <div class="search-toolbar">
                    <div class="search-input-group">
                        <div class="search-container">
                            <input
                                type="text"
                                id="studentSearch"
                                placeholder="Search student, program, or major..."
                                autocomplete="off"
                                aria-label="Search students by name, program, or major"
                            >
                            <button
                                type="button"
                                id="clearSearch"
                                class="clear-search"
                                title="Clear search"
                                aria-label="Clear search"
                            >
                                <i class="fas fa-times" aria-hidden="true"></i>
                            </button>
                        </div>
                        <button
                            type="button"
                            class="search-submit-button"
                            id="searchStudentsButton"
                            title="Search students"
                            aria-label="Search students by name, program, or major"
                        >
                            <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                        </button>
                    </div>

                    <div class="student-filters" aria-label="Filter students">
                        <label class="filter-button academic-filter" title="Filter by program">
                            <i class="filter-icon fa-solid fa-graduation-cap" aria-hidden="true"></i>
                            <select
                                id="programFilter"
                                aria-label="Filter by program"
                                data-catalog-csrf="<?= htmlspecialchars((string)$_SESSION['program_csrf_token'], ENT_QUOTES, 'UTF-8') ?>"
                            >
                                <option value="">Program: All</option>
                            </select>
                            <i class="filter-arrow fa-solid fa-chevron-down" aria-hidden="true"></i>
                        </label>
                        <label class="filter-button academic-filter" title="Filter by major">
                            <i class="filter-icon fa-solid fa-book-open" aria-hidden="true"></i>
                            <select id="majorFilter" aria-label="Filter by major">
                                <option value="">Major: All</option>
                            </select>
                            <i class="filter-arrow fa-solid fa-chevron-down" aria-hidden="true"></i>
                        </label>
                        <label class="filter-button academic-filter" title="Filter by section">
                            <i class="filter-icon fa-solid fa-layer-group" aria-hidden="true"></i>
                            <select id="sectionFilter" aria-label="Filter by section">
                                <option value="">Section: All</option>
                            </select>
                            <i class="filter-arrow fa-solid fa-chevron-down" aria-hidden="true"></i>
                        </label>
                        <label class="filter-button" title="Filter by document completion and approval">
                            <i class="filter-icon fa-solid fa-file-circle-check" aria-hidden="true"></i>
                            <select id="documentStatusFilter" aria-label="Filter by document status">
                                <option value="all" selected>Status: All</option>
                                <option value="incomplete">Incomplete</option>
                                <option value="pending">Pending</option>
                                <option value="complete">Complete</option>
                                <option value="approved">Approved</option>
                            </select>
                            <i class="filter-arrow fa-solid fa-chevron-down" aria-hidden="true"></i>
                        </label>
                        <label class="filter-button" title="Filter by deployment status">
                            <i class="filter-icon fa-solid fa-briefcase" aria-hidden="true"></i>
                            <select id="deploymentStatusFilter" aria-label="Filter by deployment status">
                                <option value="all" selected>Deployment: All</option>
                                <option value="deployed">Deployed</option>
                                <option value="pending">Pending</option>
                            </select>
                            <i class="filter-arrow fa-solid fa-chevron-down" aria-hidden="true"></i>
                        </label>
                        <button
                            type="button"
                            class="sort-button"
                            id="sortNameButton"
                            aria-label="Sort student names A to Z"
                            title="Sort student names A to Z"
                            aria-pressed="false"
                        >
                            <i class="fa-solid fa-arrow-down-a-z" aria-hidden="true"></i>
                            <span id="sortNameLabel">Sort A–Z</span>
                        </button>
                    </div>
                </div>

            </div>

        </div>


        <div
            class="bulk-student-download"
            role="group"
            aria-label="Download all student documents"
        >
            <div class="bulk-student-download-copy">
                <strong>Download all student documents</strong>
                <p>
                    Creates one ZIP for all students in your authorized Student List scope, grouped into folders by student name. Search and table filters do not limit the download.
                </p>
                <p
                    class="bulk-student-download-feedback"
                    id="bulkStudentDownloadFeedback"
                    role="status"
                    aria-live="polite"
                ></p>
            </div>
            <button
                type="button"
                class="bulk-student-download-button"
                id="bulkStudentDownloadButton"
                data-download-url="admin_department.php?ajax=student_documents_zip"
                <?= !$summaryCountsUnavailable && $totalStudentCount === 0 ? 'disabled' : '' ?>
            >
                <i class="fa-solid fa-file-zipper" aria-hidden="true"></i>
                <span>Download All Documents (ZIP)</span>
            </button>
        </div>


        <!-- =================================================
             STUDENT TABLE
        ================================================== -->

        <div
            class="table-scroll"
            tabindex="0"
            role="region"
            aria-label="Student table. Scroll horizontally to view all columns."
        >
        <table id="studentTable">

            <thead>

                <tr>

                    <th>Student Number</th>

                    <th>Name</th>

                    <th>Email Address</th>

                    <th>Academic Program</th>

                    <th>Major</th>

                    <th>Section</th>

                    <th>Documents</th>

                    <th>Approval Status</th>

                    <th>Deployment</th>

                    <th>Action</th>

                </tr>

            </thead>


            <tbody id="studentTableBody">

            <?php

            $hasStudents = false;

            foreach ($cursor as $row):

                $hasStudents = true;


                // =================================================
                // STUDENT NUMBER
                // =================================================

                $studentNumberValue = '';
                foreach (['student_number', 'student_id', 'studentId', 'studentID', 'id_number', 'school_id', 'id'] as $identifierField) {
                    $studentNumberValue = trim((string)($row[$identifierField] ?? ''));
                    if ($studentNumberValue !== '') {
                        break;
                    }
                }
                $student_number = htmlspecialchars($studentNumberValue, ENT_QUOTES, 'UTF-8');


                // =================================================
                // FIRST NAME
                // =================================================

                $first_name = htmlspecialchars(
                    (string)($row['first_name'] ?? ''),
                    ENT_QUOTES,
                    'UTF-8'
                );


                // =================================================
                // LAST NAME
                // =================================================

                $last_name = htmlspecialchars(
                    (string)($row['last_name'] ?? ''),
                    ENT_QUOTES,
                    'UTF-8'
                );


                // =================================================
                // FULL NAME
                // =================================================

                $full_name = trim(
                    $first_name . ' ' . $last_name
                );


                // =================================================
                // EMAIL
                // =================================================

                $email = htmlspecialchars(
                    (string)($row['email_address'] ?? ''),
                    ENT_QUOTES,
                    'UTF-8'
                );


                // =================================================
                // ACADEMIC PROGRAM
                // =================================================

                $academicProgramValue = '';
                foreach (['academic_program', 'program', 'course'] as $programField) {
                    $academicProgramValue = trim((string)($row[$programField] ?? ''));
                    if ($academicProgramValue !== '') {
                        break;
                    }
                }
                $academic_program = htmlspecialchars(
                    $academicProgramValue,
                    ENT_QUOTES,
                    'UTF-8'
                );

                $majorValue = '';
                foreach (['major', 'specialization', 'concentration'] as $majorField) {
                    $majorValue = trim((string)($row[$majorField] ?? ''));
                    if ($majorValue !== '') {
                        break;
                    }
                }
                $major = htmlspecialchars(
                    $majorValue,
                    ENT_QUOTES,
                    'UTF-8'
                );

                $section = htmlspecialchars(
                    trim((string)($row['section'] ?? '')),
                    ENT_QUOTES,
                    'UTF-8'
                );

                $documentsComplete = isStudentDocumentsComplete($row['documents_complete'] ?? 0);
                $documentCompletionState = $documentsComplete ? 'complete' : 'incomplete';
                $documentApprovalValue = strtolower(trim((string)($row['documents_approval_status'] ?? '')));
                $documentApprovalState = $documentApprovalValue === 'approved'
                    ? 'approved'
                    : (in_array($documentApprovalValue, ['rejected', 'disapproved'], true)
                        ? 'rejected'
                        : 'pending');
                $documentApprovalLabel = $documentApprovalState === 'approved'
                    ? 'Approved'
                    : ($documentApprovalState === 'rejected' ? 'Disapproved' : 'Pending');

                $deploymentState = 'pending';
                foreach (['ojt_status', 'deployment_status', 'status'] as $deploymentField) {
                    if (strtolower(trim((string)($row[$deploymentField] ?? ''))) === 'deployed') {
                        $deploymentState = 'deployed';
                        break;
                    }
                }
                $deploymentLabel = $deploymentState === 'deployed' ? 'Deployed' : 'Pending';


                // =================================================
                // MONGODB DOCUMENT ID
                // =================================================

                $docId = '';

                if (isset($row['_id'])) {

                    $docId = (string)$row['_id'];

                }

            ?>

                <tr
                    class="student-row"
                    data-program="<?= $academic_program ?>"
                    data-major="<?= $major ?>"
                    data-section="<?= $section ?>"
                    data-doc-complete="<?= $documentCompletionState ?>"
                    data-doc-approval="<?= $documentApprovalState ?>"
                    data-deployment="<?= $deploymentState ?>"
                >


                    <!-- STUDENT NUMBER -->

                    <td>

                        <?= $student_number !== ''
                            ? $student_number
                            : 'N/A'
                        ?>

                    </td>


                    <!-- NAME -->

                    <td>

                        <?= $full_name !== ''
                            ? $full_name
                            : 'N/A'
                        ?>

                    </td>


                    <!-- EMAIL -->

                    <td>

                        <?= $email !== ''
                            ? $email
                            : 'N/A'
                        ?>

                    </td>


                    <!-- ACADEMIC PROGRAM -->

                    <td>

                        <?= $academic_program !== ''
                            ? $academic_program
                            : 'N/A'
                        ?>

                    </td>

                    <td><?= $major !== '' ? $major : 'N/A' ?></td>

                    <td><?= $section !== '' ? $section : 'N/A' ?></td>

                    <td>
                        <button
                            type="button"
                            class="status-chip <?= $documentCompletionState ?>"
                            data-completion-filter="<?= $documentCompletionState ?>"
                            aria-label="Filter by <?= $documentCompletionState ?> documents"
                            title="Show students with <?= $documentCompletionState ?> documents"
                        >
                            <i class="fa-solid <?= $documentsComplete ? 'fa-circle-check' : 'fa-circle-exclamation' ?>" aria-hidden="true"></i>
                            <?= $documentsComplete ? 'Complete' : 'Incomplete' ?>
                        </button>
                    </td>

                    <td>
                        <button
                            type="button"
                            class="status-chip <?= $documentApprovalState ?>"
                            data-approval-filter="<?= $documentApprovalState ?>"
                            aria-label="Filter by <?= htmlspecialchars($documentApprovalLabel, ENT_QUOTES, 'UTF-8') ?> document status"
                            title="Show students whose documents are <?= htmlspecialchars($documentApprovalLabel, ENT_QUOTES, 'UTF-8') ?>"
                        >
                            <i class="fa-solid <?= $documentApprovalState === 'approved' ? 'fa-check' : ($documentApprovalState === 'rejected' ? 'fa-xmark' : 'fa-clock') ?>" aria-hidden="true"></i>
                            <?= htmlspecialchars($documentApprovalLabel, ENT_QUOTES, 'UTF-8') ?>
                        </button>
                    </td>

                    <td>
                        <button
                            type="button"
                            class="status-chip <?= $deploymentState === 'deployed' ? 'deployed' : 'deployment-pending' ?>"
                            data-deployment-filter="<?= $deploymentState ?>"
                            aria-label="Filter by <?= $deploymentLabel ?> deployment status"
                            title="Show students whose deployment status is <?= $deploymentLabel ?>"
                        >
                            <i class="fa-solid <?= $deploymentState === 'deployed' ? 'fa-briefcase' : 'fa-clock' ?>" aria-hidden="true"></i>
                            <?= $deploymentLabel ?>
                        </button>
                    </td>

                    <!-- ACTION -->

                    <td>

                        <?php if ($docId !== ''): ?>

                            <button
                                type="button"
                                class="view-btn"
                                data-student-record-id="<?= htmlspecialchars($docId, ENT_QUOTES, 'UTF-8') ?>"
                                data-student-id="<?= $student_number ?>"
                                aria-label="View student <?= $student_number !== '' ? $student_number : 'record' ?>"
                                title="View student details and documents"
                            >

                                <i class="fa-solid fa-eye" aria-hidden="true"></i>
                                <span>View</span>

                            </button>

                        <?php else: ?>

                            <span style="color:#999;">

                                No ID

                            </span>

                        <?php endif; ?>

                    </td>


                </tr>


            <?php endforeach; ?>


            <!-- =================================================
                 NO STUDENTS
            ================================================== -->

            <?php if (!$hasStudents): ?>

                <tr id="databaseEmpty">

                    <td
                        colspan="10"
                        class="no-students"
                    >

                        <i class="fas fa-user-slash"></i>

                        <br><br>

                        No registered students found.

                    </td>

                </tr>

            <?php endif; ?>


            </tbody>

        </table>
        </div>


        <!-- =================================================
             NO SEARCH RESULTS
        ================================================== -->

        <div
            class="no-results"
            id="noResults"
        >

            <i class="fas fa-user-search"></i>

            <h3>No student found</h3>

            <p>

                Try searching using a different student number,
                name, email, department, or academic program.

            </p>

        </div>


    </div>

</div>
</main>

<div
    class="student-detail-overlay"
    id="studentDetailOverlay"
    hidden
    role="dialog"
    aria-modal="true"
    aria-labelledby="studentDetailTitle"
    aria-describedby="studentDetailSubtitle"
>
    <section class="student-detail-panel" tabindex="-1">
        <header class="student-detail-header">
            <div>
                <h2 id="studentDetailTitle">Student Details</h2>
                <p id="studentDetailSubtitle">Personal information and required document review</p>
            </div>
            <button type="button" class="detail-close-button" id="closeStudentDetails" aria-label="Close student details">
                <i class="fa-solid fa-xmark" aria-hidden="true"></i>
            </button>
        </header>
        <div class="student-detail-content">
            <p class="document-review-message" id="documentReviewMessage" aria-live="polite"></p>
            <section class="detail-section" aria-labelledby="personalInfoHeading">
                <h3 id="personalInfoHeading">Personal Information</h3>
                <div class="student-info-grid" id="studentInfoGrid"></div>
            </section>
            <section class="detail-section" aria-labelledby="companyHeading">
                <h3 id="companyHeading">Selected OJT Company</h3>
                <div class="student-info-grid" id="companyInfoGrid"></div>
            </section>
            <section class="detail-section" aria-labelledby="documentsHeading">
                <h3 id="documentsHeading">Uploaded Documents</h3>
                <div class="document-review-summary" id="documentReviewSummary" aria-live="polite"></div>
                <div class="document-review-list" id="documentReviewList" style="margin-top: 12px;"></div>
            </section>
        </div>
    </section>
</div>

<!-- =========================================================
     INTERACTIVE SEARCH JAVASCRIPT
========================================================= -->

<script>

document.addEventListener("DOMContentLoaded", function () {


    // =====================================================
    // GET ELEMENTS
    // =====================================================

    const searchInput =
        document.getElementById("studentSearch");

    const clearButton =
        document.getElementById("clearSearch");

    const searchButton =
        document.getElementById("searchStudentsButton");

    const rows =
        document.querySelectorAll(".student-row");

    const noResults =
        document.getElementById("noResults");

    const programFilter = document.getElementById("programFilter");
    const majorFilter = document.getElementById("majorFilter");
    const sectionFilter = document.getElementById("sectionFilter");
    const documentStatusFilter = document.getElementById("documentStatusFilter");
    const deploymentStatusFilter = document.getElementById("deploymentStatusFilter");
    const tableBody = document.getElementById("studentTableBody");
    const sortNameButton = document.getElementById("sortNameButton");
    const sortNameLabel = document.getElementById("sortNameLabel");
    const bulkStudentDownloadButton = document.getElementById("bulkStudentDownloadButton");
    const bulkStudentDownloadFeedback = document.getElementById("bulkStudentDownloadFeedback");
    const nameCollator = new Intl.Collator(undefined, { numeric: true, sensitivity: "base" });
    let sortAscending = true;
    let sortApplied = false;
    let completionFilter = "all";
    let approvalFilter = "all";
    let deploymentFilter = "all";
    let selectedProgram = "";
    let selectedMajor = "";
    let selectedSection = "";

    if (bulkStudentDownloadButton && bulkStudentDownloadFeedback) {
        bulkStudentDownloadButton.addEventListener("click", async function () {
            const button = bulkStudentDownloadButton;
            const originalContent = button.innerHTML;
            const wasDisabled = button.disabled;

            button.disabled = true;
            button.innerHTML =
                '<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i><span>Preparing ZIP...</span>';
            bulkStudentDownloadFeedback.classList.remove("error");
            bulkStudentDownloadFeedback.textContent =
                "Preparing documents for all students in your authorized scope...";

            try {
                const response = await fetch(button.dataset.downloadUrl, {
                    credentials: "same-origin",
                    cache: "no-store",
                    headers: { Accept: "application/zip, application/json" }
                });
                const contentType = (response.headers.get("content-type") || "").toLowerCase();
                if (!response.ok || !contentType.includes("application/zip")) {
                    let message = "The student document ZIP could not be created.";
                    if (contentType.includes("application/json")) {
                        const result = await response.json();
                        if (result && result.message) {
                            message = result.message;
                        }
                    }
                    throw new Error(message);
                }

                const archive = await response.blob();
                if (archive.size === 0) {
                    throw new Error("The downloaded archive is empty.");
                }

                const disposition = response.headers.get("content-disposition") || "";
                const filename = /filename="([^"]+)"/i.exec(disposition);
                const downloadName = filename
                    ? filename[1]
                    : "Student_List_Documents.zip";
                const objectUrl = URL.createObjectURL(archive);
                const downloadLink = document.createElement("a");
                downloadLink.href = objectUrl;
                downloadLink.download = downloadName;
                document.body.appendChild(downloadLink);
                downloadLink.click();
                downloadLink.remove();
                window.setTimeout(() => URL.revokeObjectURL(objectUrl), 60000);

                const documentCount = Number(response.headers.get("X-Document-Count"));
                const studentCount = Number(response.headers.get("X-Student-Count"));
                bulkStudentDownloadFeedback.textContent =
                    "Downloaded " + downloadName +
                    (Number.isInteger(documentCount) && documentCount > 0
                        ? " with " + documentCount + " document(s)"
                        : "") +
                    (Number.isInteger(studentCount) && studentCount > 0
                        ? " for " + studentCount + " student(s)."
                        : ".");
            } catch (error) {
                console.error("Unable to download Student List documents:", error);
                bulkStudentDownloadFeedback.classList.add("error");
                bulkStudentDownloadFeedback.textContent = error instanceof Error
                    ? error.message
                    : "Unable to download the student documents.";
            } finally {
                button.disabled = wasDisabled;
                button.innerHTML = originalContent;
            }
        });
    }

    function uniqueRowValues(sourceRows, key) {
        return [...new Set([...sourceRows]
            .map(row => (row.dataset[key] || "").trim())
            .filter(Boolean))]
            .sort((left, right) => left.localeCompare(right, undefined, { sensitivity: "base" }));
    }

    function updateFilterButtonState(select, filterLabel, activeOverride) {
        const button = select.closest(".filter-button");
        const selectedOption = select.options[select.selectedIndex];
        const isActive = typeof activeOverride === "boolean"
            ? activeOverride
            : select.value !== "" && select.value !== "all";
        button.classList.toggle("is-active", isActive);
        button.title = isActive && selectedOption
            ? filterLabel + ": " + selectedOption.textContent
            : "Filter by " + filterLabel;
        select.title = button.title;
    }

    function renderAcademicFilter(
        select,
        allLabel,
        values,
        selectedValue,
        includeMissing,
        missingLabel,
        addAction,
        addActionLabel,
        addActionEnabled
    ) {
        select.textContent = "";
        const allOption = document.createElement("option");
        allOption.value = "";
        allOption.textContent = allLabel;
        select.appendChild(allOption);

        if (includeMissing) {
            const missingOption = document.createElement("option");
            missingOption.value = "__missing__";
            missingOption.textContent = missingLabel;
            select.appendChild(missingOption);
        }

        values.forEach(function (value) {
            const option = document.createElement("option");
            option.value = value;
            option.textContent = value;
            select.appendChild(option);
        });

        if (addAction) {
            let actionValue = "__action_" + addAction + "__";
            while (values.includes(actionValue)) {
                actionValue = "_" + actionValue;
            }
            const actionOption = document.createElement("option");
            actionOption.value = actionValue;
            actionOption.textContent = addActionLabel;
            actionOption.dataset.catalogAction = addAction;
            actionOption.disabled = !addActionEnabled;
            select.appendChild(actionOption);
        }

        select.value = selectedValue;
        const filterLabels = {
            programFilter: "Program",
            majorFilter: "Major",
            sectionFilter: "Section"
        };
        updateFilterButtonState(select, filterLabels[select.id]);
    }

    function updateMajorOptions() {
        const programRows = [...rows].filter(row =>
            !selectedProgram || row.dataset.program === selectedProgram
        );
        const majors = uniqueRowValues(programRows, "major");
        const hasMissingMajor = programRows.some(row => !(row.dataset.major || "").trim());
        const validMajor = selectedMajor === "__missing__"
            ? hasMissingMajor
            : (!selectedMajor || majors.includes(selectedMajor));
        if (!validMajor) {
            selectedMajor = "";
        }

        renderAcademicFilter(
            majorFilter,
            "Major: All",
            majors,
            selectedMajor,
            hasMissingMajor,
            "Major: Not recorded",
            "add_major",
            "+ Add Major...",
            selectedProgram !== ""
        );
        updateSectionOptions();
    }

    function updateSectionOptions() {
        const candidateRows = [...rows].filter(row => {
            const matchesProgram = !selectedProgram || row.dataset.program === selectedProgram;
            const matchesMajor = selectedMajor === "__missing__"
                ? !(row.dataset.major || "").trim()
                : (!selectedMajor || row.dataset.major === selectedMajor);
            return matchesProgram && matchesMajor;
        });
        const sections = uniqueRowValues(candidateRows, "section");
        const hasMissingSection = candidateRows.some(row => !(row.dataset.section || "").trim());
        const validSection = selectedSection === "__missing__"
            ? hasMissingSection
            : (!selectedSection || sections.includes(selectedSection));
        if (!validSection) {
            selectedSection = "";
        }

        renderAcademicFilter(
            sectionFilter,
            "Section: All",
            sections,
            selectedSection,
            hasMissingSection,
            "Section: Not recorded",
            "add_section",
            "+ Add Section...",
            selectedProgram !== "" && selectedMajor !== "" && selectedMajor !== "__missing__"
        );
    }

    function updateAcademicFilterOptions() {
        const programs = uniqueRowValues(rows, "program");
        if (selectedProgram && !programs.includes(selectedProgram)) {
            selectedProgram = "";
        }
        renderAcademicFilter(
            programFilter,
            "Program: All",
            programs,
            selectedProgram,
            false,
            "",
            "add_program",
            "+ Add Program...",
            true
        );
        updateMajorOptions();
    }

    function submitProgramCatalogAction(action) {
        if (action === "add_major" && selectedProgram === "") {
            window.alert("Select a program before adding a major.");
            programFilter.focus();
            return;
        }
        if (
            action === "add_section" &&
            (selectedProgram === "" || selectedMajor === "" || selectedMajor === "__missing__")
        ) {
            window.alert("Select a program and major before adding a section.");
            if (selectedProgram === "") {
                programFilter.focus();
            } else {
                majorFilter.focus();
            }
            return;
        }

        const promptLabels = {
            add_program: "Enter a program name:",
            add_major: "Enter a major name:",
            add_section: "Enter a section name:"
        };
        const promptLabel = promptLabels[action];
        if (!promptLabel) {
            return;
        }

        const name = window.prompt(promptLabel);
        if (name === null) {
            return;
        }
        const value = name.trim();
        if (value === "" || value.length > 120) {
            window.alert("Enter a name between 1 and 120 characters.");
            return;
        }

        const csrfToken = programFilter.dataset.catalogCsrf || "";
        if (csrfToken === "") {
            window.alert("Your session token is unavailable. Refresh the page and try again.");
            return;
        }

        const fields = [
            ["action", action],
            ["program_name", action === "add_program" ? value : selectedProgram],
            ["csrf_token", csrfToken]
        ];
        if (action === "add_major") {
            fields.push(["major_name", value]);
        } else if (action === "add_section") {
            fields.push(["major_name", selectedMajor], ["section_name", value]);
        }

        const form = document.createElement("form");
        form.method = "POST";
        form.action = "admin_programs.php";
        fields.forEach(function (field) {
            const input = document.createElement("input");
            input.type = "hidden";
            input.name = field[0];
            input.value = field[1];
            form.appendChild(input);
        });

        document.body.appendChild(form);
        form.submit();
    }

    function updateSummaryCardStates() {
        let selectedStatus = "all";
        let placeholderLabel = "Status: All";
        if (completionFilter === "incomplete" && approvalFilter === "pending") {
            placeholderLabel = "Status: Filtered";
        } else if (completionFilter === "incomplete" && approvalFilter === "all") {
            selectedStatus = "incomplete";
        } else if (completionFilter === "complete" && approvalFilter === "all") {
            selectedStatus = "complete";
        } else if (completionFilter === "all" && approvalFilter === "pending") {
            selectedStatus = "pending";
        } else if (completionFilter === "all" && approvalFilter === "approved") {
            selectedStatus = approvalFilter;
        } else if (completionFilter === "all" && approvalFilter === "rejected") {
            placeholderLabel = "Status: Rejected";
        }
        documentStatusFilter.options[0].textContent = placeholderLabel;
        documentStatusFilter.value = selectedStatus;
        deploymentStatusFilter.value = deploymentFilter;
        updateFilterButtonState(
            documentStatusFilter,
            "Document status",
            completionFilter !== "all" || approvalFilter !== "all"
        );
        updateFilterButtonState(
            deploymentStatusFilter,
            "Deployment status",
            deploymentFilter !== "all"
        );

        document.querySelectorAll(".status-chip[data-completion-filter]").forEach(function (button) {
            button.setAttribute(
                "aria-pressed",
                completionFilter === button.dataset.completionFilter && approvalFilter === "all"
                    ? "true"
                    : "false"
            );
        });
        document.querySelectorAll(".status-chip[data-approval-filter]").forEach(function (button) {
            button.setAttribute(
                "aria-pressed",
                approvalFilter === button.dataset.approvalFilter && completionFilter === "all"
                    ? "true"
                    : "false"
            );
        });
        document.querySelectorAll(".status-chip[data-deployment-filter]").forEach(function (button) {
            button.setAttribute(
                "aria-pressed",
                deploymentFilter === button.dataset.deploymentFilter &&
                    completionFilter === "all" &&
                    approvalFilter === "all"
                    ? "true"
                    : "false"
            );
        });
    }

    const requestedFilters = new URLSearchParams(window.location.search);
    const requestedSearch = requestedFilters.get('search') || '';
    searchInput.value = requestedSearch;
    const requestedDocumentStatus = requestedFilters.get('document_status') || '';
    if (requestedDocumentStatus === 'complete' || requestedDocumentStatus === 'incomplete') {
        completionFilter = requestedDocumentStatus;
    }
    const requestedDeploymentStatus = requestedFilters.get('deployment_status') || '';
    if (['all', 'pending', 'deployed'].includes(requestedDeploymentStatus)) {
        deploymentFilter = requestedDeploymentStatus;
    }
    const requestedProgramValue = requestedFilters.get('program') || '';
    selectedProgram = [...rows].some(row =>
        row.dataset.program === requestedProgramValue
    ) ? requestedProgramValue : '';
    const programRows = [...rows].filter(row =>
        !selectedProgram || row.dataset.program === selectedProgram
    );
    const requestedMajorValue = requestedFilters.get('major') || '';
    selectedMajor = requestedMajorValue === "__missing__"
        ? (programRows.some(row => !(row.dataset.major || "").trim()) ? "__missing__" : "")
        : (programRows.some(row => row.dataset.major === requestedMajorValue)
            ? requestedMajorValue
            : '');
    const majorRows = programRows.filter(row =>
        selectedMajor === "__missing__"
            ? !(row.dataset.major || "").trim()
            : (!selectedMajor || row.dataset.major === selectedMajor)
    );
    const requestedSectionValue = requestedFilters.get('section') || '';
    selectedSection = requestedSectionValue === '__missing__'
        ? (majorRows.some(row => !(row.dataset.section || '').trim()) ? '__missing__' : '')
        : (majorRows.some(row => row.dataset.section === requestedSectionValue)
            ? requestedSectionValue
            : '');
    updateAcademicFilterOptions();


    // =====================================================
    // SEARCH FUNCTION
    // =====================================================

    function searchStudents() {


        // Get search value

        const searchValue =
            searchInput.value
                .toLowerCase()
                .trim();


        let count = 0;


        // =================================================
        // SEARCH EACH STUDENT
        // =================================================

        rows.forEach(function (row) {


            // Get complete row text

            const rowText =
                row.textContent
                    .toLowerCase()
                    .trim();

            const matchesFilters =
                (!selectedProgram || row.dataset.program === selectedProgram) &&
                (selectedMajor === '__missing__'
                    ? !(row.dataset.major || "").trim()
                    : (!selectedMajor || row.dataset.major === selectedMajor)) &&
                (selectedSection === '__missing__'
                    ? !(row.dataset.section || '').trim()
                    : (!selectedSection || row.dataset.section === selectedSection));
            const matchesDocumentFilters =
                (completionFilter === "all" || row.dataset.docComplete === completionFilter) &&
                (approvalFilter === "all" || row.dataset.docApproval === approvalFilter);
            const matchesDeploymentFilter =
                deploymentFilter === "all" || row.dataset.deployment === deploymentFilter;

            // Check match

            if (
                matchesFilters &&
                matchesDocumentFilters &&
                matchesDeploymentFilter &&
                (searchValue === "" || rowText.includes(searchValue))
            ) {

                row.style.display = "";

                count++;

            } else {

                row.style.display = "none";

            }

        });


        // =================================================
        // SHOW NO SEARCH RESULTS
        // =================================================

        if (
            count === 0 &&
            rows.length > 0
        ) {

            noResults.style.display = "block";

        } else {

            noResults.style.display = "none";

        }


        // =================================================
        // SHOW / HIDE CLEAR BUTTON
        // =================================================

        if (searchValue !== "") {

            clearButton.style.display = "flex";

        } else {

            clearButton.style.display = "none";

        }

    }


    // =====================================================
    // LIVE SEARCH
    // =====================================================

    searchInput.addEventListener(
        "input",
        searchStudents
    );

    searchButton.addEventListener("click", function () {
        searchStudents();
        searchInput.focus();
    });

    searchInput.addEventListener("keydown", function (event) {
        if (event.key === "Enter") {
            event.preventDefault();
            searchStudents();
        }
    });

    programFilter.addEventListener("change", function () {
        const selectedOption = programFilter.options[programFilter.selectedIndex];
        if (selectedOption && selectedOption.dataset.catalogAction) {
            programFilter.value = selectedProgram;
            submitProgramCatalogAction(selectedOption.dataset.catalogAction);
            return;
        }

        selectedProgram = programFilter.value;
        selectedMajor = "";
        selectedSection = "";
        updateAcademicFilterOptions();
        searchStudents();
    });

    majorFilter.addEventListener("change", function () {
        const selectedOption = majorFilter.options[majorFilter.selectedIndex];
        if (selectedOption && selectedOption.dataset.catalogAction) {
            majorFilter.value = selectedMajor;
            submitProgramCatalogAction(selectedOption.dataset.catalogAction);
            return;
        }

        selectedMajor = majorFilter.value;
        updateFilterButtonState(majorFilter, "Major");
        selectedSection = "";
        updateSectionOptions();
        searchStudents();
    });

    sectionFilter.addEventListener("change", function () {
        const selectedOption = sectionFilter.options[sectionFilter.selectedIndex];
        if (selectedOption && selectedOption.dataset.catalogAction) {
            sectionFilter.value = selectedSection;
            submitProgramCatalogAction(selectedOption.dataset.catalogAction);
            return;
        }

        selectedSection = sectionFilter.value;
        updateFilterButtonState(sectionFilter, "Section");
        searchStudents();
    });

    const documentStatusFilters = {
        all: ["all", "all"],
        incomplete: ["incomplete", "all"],
        pending: ["all", "pending"],
        complete: ["complete", "all"],
        approved: ["all", "approved"]
    };

    documentStatusFilter.addEventListener("change", function () {
        const selectedFilters = documentStatusFilters[documentStatusFilter.value]
            || documentStatusFilters.all;
        completionFilter = selectedFilters[0];
        approvalFilter = selectedFilters[1];
        updateSummaryCardStates();
        searchStudents();
    });

    deploymentStatusFilter.addEventListener("change", function () {
        deploymentFilter = deploymentStatusFilter.value;
        updateSummaryCardStates();
        searchStudents();
    });

    document.querySelectorAll(".status-chip[data-completion-filter]").forEach(function (button) {
        button.addEventListener("click", function () {
            completionFilter = button.dataset.completionFilter;
            approvalFilter = "all";
            updateSummaryCardStates();
            searchStudents();
        });
    });

    document.querySelectorAll(".status-chip[data-approval-filter]").forEach(function (button) {
        button.addEventListener("click", function () {
            approvalFilter = button.dataset.approvalFilter;
            completionFilter = "all";
            updateSummaryCardStates();
            searchStudents();
        });
    });

    document.querySelectorAll(".status-chip[data-deployment-filter]").forEach(function (button) {
        button.addEventListener("click", function () {
            deploymentFilter = button.dataset.deploymentFilter;
            updateSummaryCardStates();
            searchStudents();
        });
    });

    sortNameButton.addEventListener("click", function () {
        sortAscending = !sortApplied || !sortAscending;
        sortApplied = true;

        const sortedRows = [...rows].sort(function (left, right) {
            const leftName = left.cells[1].textContent.trim();
            const rightName = right.cells[1].textContent.trim();
            const order = nameCollator.compare(leftName, rightName);
            return sortAscending ? order : -order;
        });

        tableBody.append(...sortedRows);
        sortNameLabel.textContent = sortAscending ? "Name A–Z" : "Name Z–A";
        const sortIcon = sortNameButton.querySelector("i");
        sortIcon.classList.toggle("fa-arrow-down-a-z", sortAscending);
        sortIcon.classList.toggle("fa-arrow-down-z-a", !sortAscending);
        sortNameButton.setAttribute("aria-label", sortAscending
            ? "Sort student names A to Z"
            : "Sort student names Z to A"
        );
        sortNameButton.title = sortNameButton.getAttribute("aria-label");
        sortNameButton.setAttribute("aria-pressed", "true");
        searchStudents();
    });


    // =====================================================
    // CLEAR SEARCH
    // =====================================================

    clearButton.addEventListener(
        "click",
        function () {
            searchInput.value = "";
            searchInput.focus();
            searchStudents();
        }
    );

    document.addEventListener("student-document-status-updated", function () {
        updateSummaryCardStates();
        searchStudents();
    });


    // =====================================================
    // INITIAL COUNT
    // =====================================================

    updateSummaryCardStates();
    searchStudents();

});

</script>

<script>
document.addEventListener("DOMContentLoaded", function () {
    const overlay = document.getElementById("studentDetailOverlay");
    const panel = overlay.querySelector(".student-detail-panel");
    const closeButton = document.getElementById("closeStudentDetails");
    const infoGrid = document.getElementById("studentInfoGrid");
    const companyGrid = document.getElementById("companyInfoGrid");
    const documentList = document.getElementById("documentReviewList");
    const reviewSummary = document.getElementById("documentReviewSummary");
    const reviewMessage = document.getElementById("documentReviewMessage");
    const csrfToken = <?= json_encode($_SESSION['document_review_csrf_token'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    let activeStudent = null;
    let lastFocusedElement = null;

    function appendInfo(target, label, value) {
        const item = document.createElement("div");
        item.className = "student-info-item";
        const labelElement = document.createElement("span");
        labelElement.textContent = label;
        const valueElement = document.createElement("strong");
        valueElement.textContent = value || "Not provided";
        item.append(labelElement, valueElement);
        target.appendChild(item);
    }

    function normalizedStatus(value) {
        const status = String(value || "").trim().toLowerCase();
        if (status === "approved") return "approved";
        if (status === "disapproved" || status === "rejected") return "disapproved";
        return "pending";
    }

    function statusLabel(status) {
        if (status === "approved") return "Approved";
        if (status === "disapproved") return "Disapproved";
        return "Awaiting Review";
    }

    function fileUrl(path, download) {
        let safePath = String(path || "").replace(/\\/g, "/").replace(/^\/+/, "");
        if (!safePath || safePath.includes("..") || /^https?:\/\//i.test(safePath)) {
            return null;
        }
        if (
            !safePath.startsWith("uploads/") &&
            !safePath.startsWith("students_documents/") &&
            !safePath.startsWith("students/uploads/") &&
            !safePath.startsWith("students/")
        ) {
            safePath = "uploads/" + safePath;
        }
        const url = new URL("../view_document.php", window.location.href);
        url.searchParams.set("file", safePath);
        if (download) url.searchParams.set("download", "1");
        return url.toString();
    }

    function actionButton(iconClass, label, className, handler, disabled) {
        const button = document.createElement("button");
        button.type = "button";
        button.className = "document-action-button" + (className ? " " + className : "");
        button.title = label;
        button.setAttribute("aria-label", label);
        button.disabled = Boolean(disabled);
        const icon = document.createElement("i");
        icon.className = iconClass;
        icon.setAttribute("aria-hidden", "true");
        button.appendChild(icon);
        button.addEventListener("click", function () {
            handler(button);
        });
        return button;
    }

    function renderDocuments(documents) {
        documentList.replaceChildren();
        if (!Array.isArray(documents) || documents.length === 0) {
            const empty = document.createElement("p");
            empty.className = "document-list-empty";
            empty.textContent = "No uploaded documents were found for this student.";
            documentList.appendChild(empty);
            return;
        }

        const seenDocumentKeys = new Set();
        documents.forEach(function (documentItem) {
            const documentId = String(documentItem.id || "").trim();
            const titleKey = String(documentItem.title || "")
                .toLocaleLowerCase()
                .replace(/[^a-z0-9]/g, "");
            const pathKey = String(documentItem.path || "")
                .replace(/\\/g, "/")
                .toLocaleLowerCase();
            const documentKeys = [
                documentId ? "id:" + documentId : "",
                titleKey ? "title:" + titleKey : "",
                pathKey ? "path:" + pathKey : ""
            ].filter(Boolean);
            if (documentKeys.some(function (key) {
                return seenDocumentKeys.has(key);
            })) {
                return;
            }
            documentKeys.forEach(function (key) {
                seenDocumentKeys.add(key);
            });

            const card = document.createElement("article");
            card.className = "document-review-card";
            const name = document.createElement("div");
            name.className = "document-review-name";
            const title = document.createElement("strong");
            title.textContent = documentItem.title || "Uploaded Document";
            const status = normalizedStatus(documentItem.approval_status);
            const badge = document.createElement("span");
            badge.dataset.status = status;
            badge.textContent = statusLabel(status);
            name.append(title, badge);

            const actions = document.createElement("div");
            actions.className = "document-review-actions";
            const downloadUrl = fileUrl(documentItem.path, true);
            const previewUrl = fileUrl(documentItem.path, false);
            actions.appendChild(actionButton(
                "fa-solid fa-download",
                "Download " + (documentItem.title || "document"),
                "",
                function () {
                    if (!downloadUrl) return;
                    const link = document.createElement("a");
                    link.href = downloadUrl;
                    link.rel = "noopener";
                    document.body.appendChild(link);
                    link.click();
                    link.remove();
                },
                !downloadUrl
            ));
            actions.appendChild(actionButton(
                "fa-solid fa-eye",
                "View " + (documentItem.title || "document"),
                "",
                function () {
                    if (previewUrl) window.open(previewUrl, "_blank", "noopener");
                },
                !previewUrl
            ));
            actions.appendChild(actionButton(
                "fa-solid fa-check",
                "Approve " + (documentItem.title || "document"),
                "approve",
                function (button) {
                    reviewDocument(documentItem, "approve", button);
                },
                !documentItem.review_key || status === "approved" || status === "disapproved"
            ));
            actions.appendChild(actionButton(
                "fa-solid fa-xmark",
                "Disapprove " + (documentItem.title || "document"),
                "reject",
                function (button) {
                    reviewDocument(documentItem, "reject", button);
                },
                !documentItem.review_key || status === "disapproved"
            ));
            card.append(name, actions);
            documentList.appendChild(card);
        });
    }

    function setReviewMessage(message, isError) {
        reviewMessage.textContent = message || "";
        reviewMessage.dataset.error = isError ? "true" : "false";
    }

    function updateStudentTableStatus(student, data) {
        const studentButton = [...document.querySelectorAll("#studentTable .view-btn")]
            .find(function (button) {
                return button.dataset.studentRecordId === student.recordId;
            });
        const row = studentButton ? studentButton.closest(".student-row") : null;
        if (!row) return;

        const approvalStatus = String(data.documents_approval_status || "pending").toLowerCase();
        const approvalState = approvalStatus === "approved"
            ? "approved"
            : (approvalStatus === "rejected" || approvalStatus === "disapproved" ? "rejected" : "pending");
        const approvalLabel = approvalState === "approved"
            ? "Approved"
            : (approvalState === "rejected" ? "Disapproved" : "Pending");
        row.dataset.docApproval = approvalState;

        const approvalButton = row.querySelector(".status-chip[data-approval-filter]");
        if (approvalButton) {
            approvalButton.dataset.approvalFilter = approvalState;
            approvalButton.className = "status-chip " + approvalState;
            approvalButton.setAttribute("aria-label", "Filter by " + approvalLabel + " document status");
            approvalButton.title = "Show students whose documents are " + approvalLabel.toLowerCase();
            const approvalIcon = document.createElement("i");
            approvalIcon.className = approvalState === "approved"
                ? "fa-solid fa-check"
                : (approvalState === "rejected" ? "fa-solid fa-xmark" : "fa-solid fa-clock");
            approvalIcon.setAttribute("aria-hidden", "true");
            approvalButton.replaceChildren(approvalIcon, document.createTextNode(approvalLabel));
        }

        const documentsComplete = Boolean(data.documents_complete);
        const completionState = documentsComplete ? "complete" : "incomplete";
        row.dataset.docComplete = completionState;
        const completionButton = row.querySelector(".status-chip[data-completion-filter]");
        if (completionButton) {
            completionButton.dataset.completionFilter = completionState;
            completionButton.className = "status-chip " + completionState;
            completionButton.setAttribute("aria-label", "Filter by " + completionState + " documents");
            completionButton.title = "Show students with " + completionState + " documents";
            const completionIcon = document.createElement("i");
            completionIcon.className = documentsComplete
                ? "fa-solid fa-circle-check"
                : "fa-solid fa-circle-exclamation";
            completionIcon.setAttribute("aria-hidden", "true");
            completionButton.replaceChildren(
                completionIcon,
                document.createTextNode(documentsComplete ? "Complete" : "Incomplete")
            );
        }

        document.dispatchEvent(new Event("student-document-status-updated"));
    }

    function renderStudentDetails(data) {
        const student = data.student || {};
        infoGrid.replaceChildren();
        [
            ["Full Name", student.name],
            ["Student Number", student.student_number],
            ["Email", student.email],
            ["Department", student.department],
            ["Program", student.program],
            ["Major", student.major],
            ["Section", student.section],
            ["Gender", student.gender],
            ["Birthdate", student.birthdate],
            ["Contact Number", student.phone],
            ["Address", student.address]
        ].forEach(function (entry) {
            appendInfo(infoGrid, entry[0], entry[1]);
        });

        companyGrid.replaceChildren();
        appendInfo(companyGrid, "OJT Company", student.company);
        const overallStatus = String(data.documents_approval_status || "pending").toLowerCase();
        reviewSummary.dataset.status = overallStatus === "approved"
            ? "approved"
            : (overallStatus === "rejected" ? "rejected" : "pending");
        let summaryText = overallStatus === "approved"
            ? "All required documents are approved. OJT deployment is unlocked."
            : (overallStatus === "rejected"
                ? "A document was disapproved. The student must re-upload it before OJT is unlocked."
                : "OJT remains locked until every required document is uploaded and approved.");
        if (data.documents_review_note) {
            summaryText += " " + data.documents_review_note;
        }
        reviewSummary.textContent = summaryText;
        renderDocuments(data.documents);
    }

    async function loadStudentDetails(student) {
        activeStudent = student;
        setReviewMessage("Loading student information and documents…", false);
        infoGrid.replaceChildren();
        companyGrid.replaceChildren();
        documentList.replaceChildren();
        reviewSummary.textContent = "";
        try {
            const url = new URL("admin_department.php", window.location.href);
            url.searchParams.set("ajax", "student_documents");
            url.searchParams.set("student_id", student.studentId);
            url.searchParams.set("student_record_id", student.recordId);
            const response = await fetch(url.toString(), {
                headers: { "Accept": "application/json" },
                credentials: "same-origin"
            });
            const data = await response.json();
            if (!response.ok || !data.success) {
                throw new Error(data.message || data.error || "Unable to load the student details.");
            }
            if (!activeStudent || activeStudent.recordId !== student.recordId) {
                return;
            }
            renderStudentDetails(data);
            setReviewMessage("", false);
        } catch (error) {
            if (activeStudent && activeStudent.recordId === student.recordId) {
                setReviewMessage(error.message || "Unable to load the student details.", true);
            }
        }
    }

    async function reviewDocument(documentItem, action, button) {
        const student = activeStudent;
        if (!student) return;
        if (
            action === "reject" &&
            !window.confirm(
                "Disapprove " + (documentItem.title || "this document") +
                " and request that the student re-upload it?"
            )
        ) {
            return;
        }

        const wasDisabled = button ? button.disabled : false;
        if (button) {
            button.disabled = true;
            button.setAttribute("aria-busy", "true");
        }
        setReviewMessage("Saving document review…", false);
        try {
            const formData = new FormData();
            formData.append("document_item_action", action);
            formData.append("document_key", documentItem.review_key);
            formData.append("student_id", student.studentId);
            formData.append("student_record_id", student.recordId);
            formData.append("csrf_token", csrfToken);
            const response = await fetch("admin_department.php", {
                method: "POST",
                body: formData,
                headers: { "Accept": "application/json" },
                credentials: "same-origin"
            });
            const data = await response.json();
            if (!response.ok || !data.success) {
                throw new Error(data.message || "Unable to save the document review.");
            }
            updateStudentTableStatus(student, data);
            await loadStudentDetails(student);
            setReviewMessage(data.message, false);
        } catch (error) {
            setReviewMessage(error.message || "Unable to save the document review.", true);
        } finally {
            if (button && button.isConnected) {
                button.disabled = wasDisabled;
                button.removeAttribute("aria-busy");
            }
        }
    }

    function openDetails(button) {
        lastFocusedElement = button;
        overlay.hidden = false;
        document.body.style.overflow = "hidden";
        panel.focus();
        loadStudentDetails({
            recordId: button.dataset.studentRecordId,
            studentId: button.dataset.studentId
        });
    }

    function closeDetails() {
        overlay.hidden = true;
        document.body.style.overflow = "";
        activeStudent = null;
        if (lastFocusedElement) lastFocusedElement.focus();
    }

    document.querySelectorAll("#studentTable .view-btn").forEach(function (button) {
        button.addEventListener("click", function () {
            openDetails(button);
        });
    });
    closeButton.addEventListener("click", closeDetails);
    overlay.addEventListener("click", function (event) {
        if (event.target === overlay) closeDetails();
    });
    document.addEventListener("keydown", function (event) {
        if (!overlay.hidden && event.key === "Escape") closeDetails();
    });
});
</script>

</body>

</html>