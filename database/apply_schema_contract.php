<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/schema_contract.php';

$apply =
    in_array('--apply', $argv, true) &&
    in_array('--confirm', $argv, true);

if (
    in_array('--apply', $argv, true) &&
    !$apply
) {
    fwrite(STDERR, "Applying schema validators requires both --apply and --confirm.\n");
    exit(2);
}

$database =
    getMongoDbConnection();

$collectionNames =
    ojtrackDatabaseCollectionNames();

$contract =
    ojtrackSchemaContract();
$requestedEntity = null;
foreach ($argv as $argument) {
    if (str_starts_with($argument, '--entity=')) {
        $requestedEntity = substr($argument, strlen('--entity='));
        break;
    }
}

if ($requestedEntity !== null) {
    if (!array_key_exists($requestedEntity, $contract)) {
        fwrite(STDERR, "Unknown schema entity: {$requestedEntity}\n");
        exit(2);
    }
    $contract = [$requestedEntity => $contract[$requestedEntity]];
}

$existingCollections = [];

foreach ($database->listCollections() as $collectionInfo) {
    $existingCollections[$collectionInfo->getName()] =
        $collectionInfo->getOptions()['validator'] ?? null;
}

$plannedValidators = [];
$mappedCollections = [];

foreach ($contract as $entity => $definition) {
    $entityCollectionNames = $collectionNames[$entity] ?? null;
    if (is_string($entityCollectionNames)) {
        $entityCollectionNames = [$entityCollectionNames];
    }

    if (!is_array($entityCollectionNames) || $entityCollectionNames === []) {
        fwrite(STDERR, "No configured collection for schema entity: {$entity}\n");
        exit(1);
    }

    foreach (array_unique($entityCollectionNames) as $collectionName) {
        if (!is_string($collectionName) || $collectionName === '') {
            fwrite(STDERR, "Invalid collection mapping for schema entity: {$entity}\n");
            exit(1);
        }

        if (isset($mappedCollections[$collectionName])) {
            fwrite(
                STDERR,
                "Schema entities {$mappedCollections[$collectionName]} and {$entity} map to the same collection {$collectionName}; no validators have been applied.\n"
            );
            exit(1);
        }
        $mappedCollections[$collectionName] = $entity;

        if (!array_key_exists($collectionName, $existingCollections)) {
            echo "[SKIP] {$entity} -> {$collectionName}: collection does not exist; no collection will be created.\n";
            continue;
        }

        $validator = [
            '$jsonSchema' => [
                'bsonType' => 'object',
                'title' => $definition['title'],
                'properties' => $definition['properties'],
            ],
        ];
        if (isset($definition['required'])) {
            $validator['$jsonSchema']['required'] = $definition['required'];
        }
        if (array_key_exists('additionalProperties', $definition)) {
            $validator['$jsonSchema']['additionalProperties'] = $definition['additionalProperties'];
        }
        $validationLevel = $definition['validationLevel'] ?? 'moderate';
        $validationAction = $definition['validationAction'] ?? 'warn';

        $existingValidator =
            $existingCollections[$collectionName];

        if ($existingValidator !== null) {
            fwrite(
                STDERR,
                "Existing validator found on {$collectionName}; refusing to overwrite or replace it. No validators have been applied.\n"
            );
            exit(1);
        }

        $plannedValidators[$entity . ':' . $collectionName] = [
            'entity' => $entity,
            'collection' => $collectionName,
            'validator' => $validator,
            'validationLevel' => $validationLevel,
            'validationAction' => $validationAction,
            'additionalProperties' => $definition['additionalProperties'] ?? true,
        ];
    }
}

foreach ($plannedValidators as $entity => $plan) {
    $entity = $plan['entity'];
    $collectionName = $plan['collection'];

    if (!$apply) {
        $fieldPolicy = $plan['additionalProperties'] === false
            ? 'unknown fields are disallowed by the schema rule'
            : 'additional fields remain allowed';
        echo "[DRY RUN] {$entity} -> {$collectionName}: would install {$plan['validationLevel']}/{$plan['validationAction']} field validation; {$fieldPolicy}.\n";
        continue;
    }

    $database->command([
        'collMod' => $collectionName,
        'validator' => $plan['validator'],
        'validationLevel' => $plan['validationLevel'],
        'validationAction' => $plan['validationAction'],
    ]);

    echo "[APPLIED] {$entity} -> {$collectionName}: {$plan['validationLevel']}/{$plan['validationAction']} validation installed.\n";
}

if (!$apply) {
    echo "No database changes were made. Review the mappings, then run with --apply --confirm to install the planned validators.\n";
}
