# OJTRACK MongoDB schema alignment

The application uses MongoDB, so the requested primary-key/foreign-key design
is represented as MongoDB documents and references rather than relational
tables. MongoDB's generated `_id` is the primary identifier. References such
as `student_id` and `company_id` may remain strings or ObjectIds while existing
records and application flows are migrated.

## Collection mapping

| Model | Collection |
| --- | --- |
| Student | Configured students collection (defaults to `students`) |
| Adviser | Configured advisers collection (defaults to `adviser`) |
| Admin | Configured admins collection (defaults to `admin`) |
| Sub Admin | Configured superadmin collection (defaults to `sub_admin`) |
| Company | `ojt_companies` |
| Document submissions | `documents` |
| Activity Log | `activity_logs` |
| Tracking | `ojt_tracking` |
| Deployment workflow | `deployments` |
| Document requirement definitions | `document_requirements` |
| Pending registration/OTP workflow | `pending_registrations` |

The deployment, document-requirement, and pending-registration collections
support existing placement, document-upload, and email-verification workflows.
They are intentionally retained in addition to the requested entities.
The codebase also has legacy plural-name account collections (`admins`,
`advisers`) and a legacy `superadmin` collection, so the installer checks
those alongside the configured account collection names.

## Files and operational data

Uploaded profile pictures and student documents remain files on disk. MongoDB
stores their relative/managed paths and related metadata; the schema installer
does not move, delete, or rewrite files. Document metadata includes requirement
identifiers/names, approval state, deadlines, upload/update timestamps, and
custom-requirement file references. Keep the upload directories and their
existing backup policy in place.

Known upload locations include `uploads/profile_pictures/`,
`uploads/admin_profiles/`, `students_documents/<DEPARTMENT>/`, and
`uploads/document_templates/`. The related MongoDB paths are stored as strings
on student, document, and document-requirement records. These directories
should be included in deployment backups alongside the MongoDB database.

The contract also retains fields used by existing registration verification,
document completion, student GPS permission/request/sharing, deployment, and
activity-log flows. These are not discarded simply because they were absent
from the initial entity list. Field aliases and legacy BSON types are accepted
to avoid breaking existing records and write paths.

## Safe rollout

`schema_contract.php` describes supported fields and compatible BSON types.
The CLI installer defaults to a dry run and only considers collections that
already exist. It does not create or drop collections, delete fields or
documents, rename fields, or alter uploaded files. It installs validators with
MongoDB `validationLevel: moderate` and `validationAction: warn`, and leaves
unlisted properties allowed.

Run a dry run from the project root:

```text
php database/apply_schema_contract.php
```

The script refuses to continue if any mapped collection already has a
validator, so existing validation rules are never silently replaced. Review
the reported collection mapping and contract before any approved application.
Applying the proposed warning-only validators requires an explicit invocation:

```text
php database/apply_schema_contract.php --apply --confirm
```

No live database changes have been made as part of this code change.
