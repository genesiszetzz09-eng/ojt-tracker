# OJTRACK System Flowchart

The diagrams below reflect the current PHP routes and decision points. “SIPP Coordinator” and “Director/OJT Head” are the user-facing role names; the code still uses internal role values such as `admin` and `superadmin`.

## 1. Registration, sign-in, and password recovery

```mermaid
flowchart TD
    A([Start]) --> B[index.php<br/>Landing page]
    B --> C{Choose an action}

    C -->|Register| D[Registrationpage.html<br/>Enter email and password]
    D --> E{Registration details valid<br/>and email available?}
    E -->|No| D
    E -->|Yes| F[register.php<br/>Save pending registration and send OTP]
    F --> G[verify_registration.php<br/>Enter emailed OTP]
    G --> H{OTP valid and not expired?}
    H -->|Incorrect| G
    H -->|Expired or registration missing| D
    H -->|Yes| I[Create student account<br/>profile_completed = false]
    I --> J[main_login.php]

    C -->|Sign in| J
    J --> K{Credentials match exactly one account?}
    K -->|No match or inactive admin/adviser| L[Show login error]
    L --> J
    K -->|More than one match| M[Show account-conflict error<br/>Contact support]
    K -->|Student| N{New student's profile<br/>is incomplete?}
    N -->|Yes| O[complete_student_profile.php]
    O --> P{Profile validates and saves?}
    P -->|No| O
    P -->|Yes| Q[students/Homepage.php]
    N -->|No| Q
    K -->|Adviser| R[adviserpage.php]
    K -->|SIPP Coordinator<br/>internal role: admin| S[admin/adminpage.php]
    K -->|Director/OJT Head<br/>internal role: superadmin| T[superadmin.php]

    J -->|Forgot password| U[forgot_password.php<br/>Enter student ID, department,<br/>and registered email]
    U --> V{Student details match?}
    V -->|No| U
    V -->|Yes| W[Email a recovery code<br/>and create expiring recovery token]
    W --> X[reset_password.php<br/>Enter code and new password]
    X --> Y{Code valid, not expired,<br/>attempts remain, passwords match?}
    Y -->|No| X
    Y -->|Yes| Z[reset_password_process.php<br/>Update student password]
    Z --> J
```

## 2. Student documents and OJT pre-application

```mermaid
flowchart TD
    A[Student signs in] --> B{Profile complete?}
    B -->|No| C[Complete student profile]
    C --> D[students/Homepage.php]
    B -->|Yes| D

    D --> E[students/documents.php<br/>View required documents and statuses]
    E --> F[students/upload_documents.php<br/>Upload or re-upload documents]
    F --> G{Required documents complete?}
    G -->|No| F
    G -->|Yes| H[Submit documents for review]
    H --> I[SIPP Coordinator reviews documents<br/>admin/admin_department.php]
    I --> J{Documents approved?}
    J -->|Rejected| K[Student sees feedback and re-uploads]
    K --> F
    J -->|Still pending| I
    J -->|Approved| L[Required documents recorded<br/>complete and approved]

    L --> M[Student opens students/deployment.php<br/>Pre Application Form]
    M --> N{Company choice}
    N -->|Existing company| O[Select company and submit request]
    N -->|New company| P[Enter company details<br/>and confirm its map location]
    O --> Q[students/save_deployment.php]
    P --> Q
    Q --> R{Documents are still complete and approved,<br/>no pending request, and not already deployed?}
    R -->|No| S[Show validation or request-status error]
    S --> M
    R -->|Yes| T[Create Pending deployment request]
    T --> U[Adviser reviews request<br/>for the student's department]
    U --> V{Adviser decision}
    V -->|Reject with reason| W[Mark request Rejected<br/>and show reason to student]
    W --> M
    V -->|Approve| X[Mark request Approved<br/>and student OJT status Deployed]
    X --> Y{New company submitted by student?}
    Y -->|Yes| Z[Add approved company to company records]
    Y -->|No| AA[Use existing company record]
    Z --> AB[Student views deployment status]
    AA --> AB
```

## 3. Adviser and staff workflows

```mermaid
flowchart TD
    A[Adviser signs in] --> B[adviserpage.php]
    B --> C[View assigned program/section students<br/>and department records]
    B --> D[Request a program/section assignment]
    D --> E[SIPP Coordinator reviews request<br/>admin/admin_section_requests.php]
    E --> F{Approved?}
    F -->|No| G[Assignment is not added]
    F -->|Yes| C
    C --> H[Review pending company requests]
    H --> I[Approve or reject with reason]
    I --> J[adviser/adviser_company_request_action.php<br/>Checks department and approved documents]
    J --> K[Update deployment and student OJT status]
    C --> L[View student location when<br/>the student has shared it with the adviser]
    C --> M[Use adviser reports, evaluations,<br/>and activity log]

    N[SIPP Coordinator signs in] --> O[admin/adminpage.php]
    O --> P[Work within assigned department]
    P --> Q[Review student document submissions<br/>in admin/admin_department.php]
    P --> R[Approve or reject adviser<br/>program/section requests]
    P --> S[Manage departmental student records,<br/>reports, and related activities]

    T[Director/OJT Head signs in] --> U[superadmin.php]
    U --> V[System-wide dashboard and administration]
    V --> W[Manage users and departments]
    V --> X[View system-wide activity and reports]
```

## Source routes checked

- [index.php](./index.php), [main_login.php](./main_login.php), [register.php](./register.php), [verify_registration.php](./verify_registration.php), [complete_student_profile.php](./complete_student_profile.php)
- [forgot_password_process.php](./forgot_password_process.php), [reset_password.php](./reset_password.php), [reset_password_process.php](./reset_password_process.php)
- [students/Homepage.php](./students/Homepage.php), [students/documents.php](./students/documents.php), [students/upload_documents.php](./students/upload_documents.php), [admin/admin_department.php](./admin/admin_department.php)
- [students/deployment.php](./students/deployment.php), [students/save_deployment.php](./students/save_deployment.php), [adviser/adviser_company_request_action.php](./adviser/adviser_company_request_action.php)
- [admin/admin_section_requests.php](./admin/admin_section_requests.php), [adviser/adviser_documents.php](./adviser/adviser_documents.php), [admin/adminpage.php](./admin/adminpage.php), [superadmin.php](./superadmin.php)
