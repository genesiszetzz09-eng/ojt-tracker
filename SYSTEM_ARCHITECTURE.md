# OJTRACK System Architecture

This document describes the architecture visible in the current OJTRACK source
code. It is an implementation-oriented view: the project is a PHP web
application with role-specific pages, shared MongoDB access, server-side file
uploads, and a Gmail API integration for OTP email. It does not assume a
particular production web server, hosting provider, or network topology.

## Architecture overview

```mermaid
%%{init: {"theme": "base", "themeVariables": {"fontFamily": "Arial, sans-serif", "fontSize": "14px", "lineColor": "#64748b", "primaryTextColor": "#172033", "clusterBkg": "#f8fafc", "clusterBorder": "#cbd5e1"}}}%%
flowchart LR
    subgraph PEOPLE["People using OJTRACK"]
        STUDENT(["Student"])
        ADMIN(["SIPP Coordinator"])
        ADVISER(["Adviser"])
        SUPERADMIN(["Director/OJT Head"])
    end

    subgraph CLIENT["User device"]
        BROWSER["Web browser<br/>HTML, CSS, JavaScript"]
        GEO["Browser geolocation API<br/>permission-controlled"]
    end

    subgraph APPHOST["OJTRACK PHP application"]
        WEB["PHP page / request handling<br/>server-rendered pages + request handlers"]
        AUTH["Authentication, sessions<br/>and role checks"]
        STUDENT_MOD["Student workflows<br/>registration, profile completion, documents,<br/>pre-application and location sharing"]
        ADMIN_MOD["SIPP Coordinator workflows<br/>department-scoped document review,<br/>adviser assignment approvals and reports"]
        ADVISER_MOD["Adviser workflows<br/>assigned-student monitoring,<br/>company request decisions and evaluations"]
        SA_MOD["Director/OJT Head workflows<br/>global user/department management,<br/>reports and activity monitoring"]
        SHARED["Shared application services<br/>db_connect.php, collection helpers,<br/>activity logging"]
        UPLOAD["Upload handlers<br/>validate and save submitted files"]

        WEB --> AUTH
        AUTH --> STUDENT_MOD
        AUTH --> ADMIN_MOD
        AUTH --> ADVISER_MOD
        AUTH --> SA_MOD
        STUDENT_MOD --> SHARED
        ADMIN_MOD --> SHARED
        ADVISER_MOD --> SHARED
        SA_MOD --> SHARED
        STUDENT_MOD --> UPLOAD
        ADMIN_MOD --> UPLOAD
        UPLOAD --> SHARED
    end

    subgraph PERSISTENCE["Application data and files"]
        MONGO[("MongoDB database<br/>default: ojt_track")]
        DISK[("Server filesystem<br/>profile pictures, student documents,<br/>templates and related uploads")]
    end

    subgraph EXTERNAL["External services and browser capability"]
        GMAIL["Gmail API<br/>OAuth 2.0"]
    end

    STUDENT --> BROWSER
    ADMIN --> BROWSER
    ADVISER --> BROWSER
    SUPERADMIN --> BROWSER
    BROWSER <-->|HTTP request / HTML response| WEB
    GEO -->|Location only after browser permission| BROWSER
    BROWSER -->|Permitted tracking request| STUDENT_MOD
    SHARED <-->|MongoDB PHP library| MONGO
    UPLOAD -->|Persist uploaded content| DISK
    UPLOAD -->|Persist file metadata / paths| SHARED
    STUDENT_MOD -->|Registration and recovery OTP| GMAIL

    classDef people fill:#dbeafe,stroke:#2563eb,stroke-width:1.5px,color:#172554
    classDef client fill:#fef3c7,stroke:#d97706,stroke-width:1.5px,color:#451a03
    classDef app fill:#ffffff,stroke:#64748b,stroke-width:1.2px,color:#172033
    classDef data fill:#dcfce7,stroke:#16a34a,stroke-width:1.5px,color:#052e16
    classDef external fill:#fce7f3,stroke:#db2777,stroke-width:1.5px,color:#500724
    class STUDENT,ADMIN,ADVISER,SUPERADMIN people
    class BROWSER,GEO client
    class WEB,AUTH,STUDENT_MOD,ADMIN_MOD,ADVISER_MOD,SA_MOD,SHARED,UPLOAD app
    class MONGO,DISK data
    class GMAIL external
    style PEOPLE fill:#eff6ff,stroke:#93c5fd,stroke-width:1px
    style CLIENT fill:#fffbeb,stroke:#fcd34d,stroke-width:1px
    style APPHOST fill:#f8fafc,stroke:#94a3b8,stroke-width:1px
    style PERSISTENCE fill:#f0fdf4,stroke:#86efac,stroke-width:1px
    style EXTERNAL fill:#fdf2f8,stroke:#f9a8d4,stroke-width:1px
```

## Application workflow

The shared login identifies the role from the matching account; users do not
choose a role on the login page. New student registration is a separate
email-OTP path. The detailed page-by-page flow is in
[SYSTEM_FLOWCHART.md](./SYSTEM_FLOWCHART.md).

```mermaid
flowchart TD
    A[index.php<br/>Landing page] --> B{Register or sign in?}
    B -->|Register student| C[Registrationpage.html<br/>Email and password]
    C --> D[register.php<br/>Save pending registration and send OTP]
    D --> E[verify_registration.php<br/>Verify OTP]
    E --> F{OTP valid and not expired?}
    F -->|No| C
    F -->|Yes| G[Create student account<br/>profile_completed = false]
    G --> H[main_login.php]
    B -->|Sign in| H

    H --> I{Credentials match exactly one role account?}
    I -->|No| H
    I -->|Student with incomplete profile| J[complete_student_profile.php]
    J --> K[Student homepage]
    I -->|Student with completed profile| K
    I -->|SIPP Coordinator| L[Department-scoped coordinator dashboard]
    I -->|Adviser| M[Adviser dashboard and assigned records]
    I -->|Director/OJT Head| N[System-wide dashboard]

    K --> O[Student uploads required documents]
    O --> P[SIPP Coordinator reviews documents]
    P -->|Rejected: re-upload| O
    P -->|Approved| Q[Student submits company pre-application]
    Q --> R[Adviser reviews request for student's department]
    R -->|Rejected with reason| Q
    R -->|Approved| S[Student marked Deployed;<br/>new company recorded if applicable]

    M --> T[Adviser may request program/section assignments]
    T --> L
```

## Main components

| Component | Responsibility in the current application |
| --- | --- |
| Browser UI | Presents PHP-generated pages and runs page JavaScript. The browser supplies geolocation only after the user grants permission. |
| PHP application | Handles page requests, form submissions, authentication/session flows, role-specific business logic, and rendered responses. Student, SIPP Coordinator, adviser, and Director/OJT Head pages share application helpers rather than communicating through a separately defined service API. |
| Shared MongoDB access | `db_connect.php` reads environment configuration, creates the MongoDB PHP client/database connection, provides collection helpers, and provides the shared activity-log writer. |
| MongoDB | Stores accounts and application records. The application uses MongoDB documents and references, not relational SQL tables or database-enforced foreign keys. |
| Filesystem uploads | Stores uploaded content on the application server's filesystem. MongoDB records retain file paths and associated metadata; the files themselves are not stored in MongoDB. |
| Gmail integration | `gmail_otp.php` sends registration and student password-recovery OTP messages through the Gmail API using OAuth 2.0. |

## Data stores

The following are the runtime defaults configured in `db_connect.php`; names
can be overridden through environment settings. Collection names may therefore
differ in a particular installation.

| Data | Runtime default |
| --- | --- |
| Database | `ojt_track` |
| Student accounts | `students` |
| SIPP Coordinator accounts (internal role: admin) | `admin` |
| Adviser accounts | `adviser` |
| Director/OJT Head accounts (internal role: superadmin) | `super_admin` |
| Deployment records | `deployments` |
| Student document records | `documents` |
| Company records | `ojt_companies` |
| Activity events | `activity_log` |
| Location tracking | `ojt_tracking` |
| Pending registration and OTP state | `pending_registrations` |
| Document requirements | `document_requirements` |
| Evaluation records | The adviser evaluation workflow persists evaluation data in MongoDB; its collection mapping should be verified against the active environment/configuration before treating a particular collection name as universal. |

Student registration first stores the email, password hash, OTP hash, and OTP
expiry in `pending_registrations`. After OTP verification, the pending record is
removed and a student account is created with `profile_completed` set to
`false`. The student then completes their profile (including student number,
name, contact number, department, program, and section) before reaching the
student homepage. The shared login checks the submitted email and password
against the role account collections; it does not ask the user to select a
role. New registration and recovery OTPs are sent through Gmail.

Activity events use role-specific account references and event fields as
implemented by the shared activity logger. The superadmin activity page can
monitor admin/adviser events; role-specific log management remains scoped to
the signed-in user's own records. In the interface, those internal roles are
presented as Director/OJT Head and SIPP Coordinator.

File locations in the project include `uploads/profile_pictures/`,
`uploads/admin_profiles/`, `students_documents/<DEPARTMENT>/`, and
`uploads/document_templates/`. MongoDB stores the related paths/metadata. A
deployment backup therefore needs both the MongoDB data and the applicable
upload directories.

## Typical request and data paths

1. A visitor opens `index.php` and either registers a student account or signs
   in through `main_login.php`. Login searches the configured student, admin,
   adviser, and superadmin account collections; a unique match creates the
   corresponding session and routes the user to that role's dashboard.
2. Student registration creates a pending OTP record. After successful email
   verification, the student account is created with an incomplete profile;
   the student completes that profile before using the student homepage.
3. Students upload required documents. A SIPP Coordinator reviews the
   submissions. Rejected documents return to the student for correction and
   re-upload; complete, approved documents unlock the OJT company
   pre-application.
4. A student submits a request for an existing company or proposes a new
   company. The request remains pending until an adviser reviews it for the
   student's department. Approval marks the student deployed and records a
   newly proposed company when applicable; rejection stores a reason.
5. Advisers see students through approved program/section assignments. A SIPP
   Coordinator reviews assignment requests within the coordinator's
   department scope. Advisers also have department-scoped student monitoring
   and related reporting/evaluation tools.
6. SIPP Coordinator pages apply department scope. Director/OJT Head pages
   provide system-wide user/department administration and activity/report
   views.
7. Upload flows save files on the server and persist file paths and related
   metadata in MongoDB. Location tracking uses browser geolocation only after
   the required user permission and application conditions are met.
8. Registration and student password recovery store verification state in
   MongoDB and request OTP delivery through the Gmail API. Student home,
   adviser notifications, and the SIPP Coordinator and Director/OJT Head
   sidebars show an in-app reminder when the recorded password age reaches
   30 days. Password changes through profiles or coordinator resets restart
   the age.
9. Director/OJT Head account creation emails Advisers and SIPP Coordinators a
   unique temporary password using the `CDST-` prefix and a cryptographically
   random 11-digit suffix. These accounts must change it before accessing
   other application pages. Adviser creation also requires a department-based
   program selection and a section, with 4A through 4G suggested and manual
   section entry supported. Superadmin edits can change an adviser's program;
   the existing assigned sections are retained under the selected program.

## Configuration and architecture boundaries

- `monngodb/.env` is the project's environment-configuration location. It
  contains secrets and must not be published or included in architecture
  diagrams. `db_connect.php` reads the MongoDB URI and optional database and
  collection overrides.
- Composer declares the `mongodb/mongodb` PHP library. PHP's MongoDB extension
  is also required by the runtime.
- The project contains legacy and alternate page paths in addition to the
  shared role login. The diagram groups those pages by responsibility rather
  than implying every user enters through one exclusive route.
- The source establishes a PHP application and local filesystem upload paths,
  but does not by itself establish whether production uses Apache, Nginx,
  containers, a particular cloud provider, or a separate static-asset CDN.
- `database/SCHEMA.md` documents an `activity_logs` mapping while the runtime
  default in `db_connect.php` is `activity_log`. This document reports the
  runtime default; check the environment override and actual database when
  diagnosing a deployed system.
- `database/SCHEMA.md` also lists legacy collection mappings. Those mappings
  and historical record names may differ from the runtime defaults above.
- Company records are not referenced consistently by every route: shared
  configuration defaults to `ojt_companies`, while some company-request and
  department workflows select a collection named `company` directly. Check
  the active database and route-specific collection use when tracing company
  writes or reads.

## Source files referenced

- [Database connection and collection configuration](./db_connect.php)
- [Shared role login](./main_login.php)
- [Gmail OTP integration](./gmail_otp.php)
- [Composer dependencies](./composer.json)
- [MongoDB schema notes](./database/SCHEMA.md)
- [Student dashboard and tracking flow](./students/Homepage.php)
- [Student document upload](./students/upload_documents.php)
- [Student deployment request](./students/save_deployment.php)
- [SIPP Coordinator document review](./admin/admin_department.php)
- [Adviser company-request review](./adviser/adviser_company_request_action.php)
- [Adviser assignment requests](./admin/admin_section_requests.php)
- [Adviser monitoring](./adviser/adviser_intern_monitoring.php)
- [Adviser evaluation](./adviser/adviser_evaluation.php)
- [System flowchart](./SYSTEM_FLOWCHART.md)
