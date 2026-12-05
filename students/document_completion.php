<?php

function hasCompletedRequiredDocuments(string $studentId, $documentsCollection, $requirementsCollection): bool
{
    if (trim($studentId) === '') {
        return false;
    }

    try {
        $identifierFields = [
            'student_number',
            'student_id',
            'studentId',
            'studentID',
            'id',
            'id_number',
            'school_id'
        ];
        $identifiers = [$studentId => true];
        $identifierClauses = [];
        foreach (array_keys($identifiers) as $identifier) {
            foreach ($identifierFields as $field) {
                $identifierClauses[] = [$field => $identifier];
                if (ctype_digit($identifier)) {
                    $identifierClauses[] = [$field => (int)$identifier];
                }
            }
        }
        $studentQuery = ['$or' => $identifierClauses];

        $document = $documentsCollection->findOne([
            '$and' => [
                $studentQuery,
                ['record_type' => ['$ne' => 'requirement_submission']]
            ]
        ]);
        $uploadedRequirements = $document['custom_requirements'] ?? [];
        if (is_object($uploadedRequirements)) {
            $uploadedRequirements = (array) $uploadedRequirements;
        }
        if (!is_array($uploadedRequirements)) {
            $uploadedRequirements = [];
        }

        $submittedRequirementIds = [];
        foreach ($documentsCollection->find([
            '$and' => [
                $studentQuery,
                ['record_type' => 'requirement_submission']
            ]
        ]) as $submission) {
            $requirementId = (string)($submission['requirement_id'] ?? '');
            if (
                $requirementId !== '' &&
                trim((string)($submission['file_path'] ?? '')) !== ''
            ) {
                $submittedRequirementIds[$requirementId] = true;
            }
        }

        $requiredCount = 0;
        foreach ($requirementsCollection->find(['status' => 'active']) as $requirement) {
            $required = $requirement['is_required'] ?? false;
            if (!($required === true || $required === 1 || $required === '1')) {
                continue;
            }

            $requiredCount++;
            $requirementId = (string) ($requirement['_id'] ?? '');
            if (
                $requirementId === '' ||
                (
                    empty($uploadedRequirements[$requirementId]) &&
                    empty($submittedRequirementIds[$requirementId])
                )
            ) {
                return false;
            }
        }

        return $requiredCount > 0;
    } catch (Throwable $e) {
        error_log('Required document completion check failed: ' . $e->getMessage());
        return false;
    }
}