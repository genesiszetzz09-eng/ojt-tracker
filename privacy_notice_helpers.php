<?php
declare(strict_types=1);

function ojtrackDefaultPrivacyNotice(): array
{
    return [
        'title' => 'Republic Act No. 10173 - Data Privacy Act of 2012',
        'intro' => "OJTRACK processes student location information for OJT monitoring and to help verify activity at the student's assigned Host Training Establishment (OJT company).",
        'information_collected' => "GPS coordinates and location accuracy sent by the student's device.",
        'collection_timing' => 'Only after an OJT monitoring request is presented, the student accepts it, and browser location access is allowed. Location updates are limited to OJT hours, 8:00 AM to 5:00 PM (Philippine time).',
        'who_access' => 'Authorized OJTRACK administrators and advisers for OJT monitoring and verification.',
        'student_choice' => 'Students may decline a location request. Location sharing through this feature will not start unless the request is accepted and browser access is granted. Contact the OJT coordinator with questions about the monitoring process.',
        'retention' => "Location records are retained according to the institution's approved records-retention schedule and applicable law. Ask the school's Data Protection Officer or OJT coordinator for the applicable retention period.",
        'rights' => "Under RA 10173, students may ask to be informed about, access, or correct their personal data, and exercise other rights available under the law. Contact the school's Data Protection Officer to exercise these rights or raise privacy concerns.\n\nThis notice describes OJTRACK's location-tracking feature; it does not replace the institution's full privacy notice."
    ];
}

function ojtrackLoadPrivacyNotice(string $filePath): array
{
    $defaults = ojtrackDefaultPrivacyNotice();
    if (!is_file($filePath)) {
        return $defaults;
    }
    if (!is_readable($filePath)) {
        throw new RuntimeException('The saved privacy notice is not readable.');
    }

    $contents = file_get_contents($filePath);
    if ($contents === false) {
        throw new RuntimeException('The saved privacy notice could not be read.');
    }

    $savedNotice = json_decode($contents, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($savedNotice)) {
        throw new RuntimeException('The saved privacy notice contains invalid data.');
    }

    $notice = [];
    foreach ($defaults as $field => $defaultValue) {
        $value = $savedNotice[$field] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new RuntimeException('The saved privacy notice is missing required content.');
        }
        $notice[$field] = $value;
    }

    return $notice;
}
