<?php

declare(strict_types=1);

// Declare the release scenarios independently of PHPBench discovery.
$report = isset($argv[1]) ? file_get_contents($argv[1]) : false;
if ($report === false) {
    throw new RuntimeException('Cannot read PHPBench report.');
}
$report = preg_replace('/\x1b\[[0-9;]*m/', '', $report);
$plain = static fn(string ...$subjects): array => array_fill_keys($subjects, ['']);
$expected = [
    'CqrsBench' => $plain(
        'benchCommandDispatchWithoutMiddleware', 'benchCommandDispatchWithTwoMiddlewares',
        'benchCommandDispatchWithEightMiddlewares', 'benchQueryHandleWithoutMiddleware',
        'benchQueryHandleWithTwoMiddlewares', 'benchQueryHandleWithEightMiddlewares',
        'benchReflectionCommandMetadataLookup',
    ),
    'AttributeBench' => array_fill_keys([
        'benchOperationConstruction', 'benchOperationCompletion', 'benchOperationWithAttribute',
        'benchOperationWithoutAttribute', 'benchOperationWithAttributes', 'benchContextConstruction',
        'benchContextWithAttribute', 'benchContextWithoutAttribute', 'benchContextWithAttributes',
    ], ['attributes-0', 'attributes-4', 'attributes-32', 'attributes-128']),
    'MetadataBench' => $plain(
        'benchPresentRepeated', 'benchAbsentRepeated', 'benchPresentFreshProvider',
        'benchAbsentFreshProvider', 'benchUnavailableClass',
    ),
    'RuntimeBench' => $plain(
        'benchCommandDispatch', 'benchCommandDispatchWithEvents', 'benchQueryDispatch',
        'benchBatchDispatch16', 'benchCommandHandlerLookup', 'benchQueryHandlerLookup',
        'benchMatchingListenerLookup', 'benchFilteredListenerLookup', 'benchContainerAndBusComposition',
    ),
    'RegistrationBench' => ['benchBuildRegistrationMaps' => ['small', 'distributed', 'dense-listeners']],
    'RoutingBench' => array_fill_keys(
        ['benchCommandResolverSupports', 'benchQueryResolverSupports'],
        ['delegates-0', 'delegates-1', 'delegates-4', 'delegates-16'],
    ) + array_fill_keys(
        ['benchLocateListeners', 'benchBuildListenerLocator'],
        ['filtered-1', 'mixed-1', 'all-1', 'filtered-32', 'mixed-32', 'all-32', 'filtered-256', 'mixed-256', 'all-256'],
    ),
    'OperationLifecycleBench' => $plain(
        'benchStandaloneOperation', 'benchOperationWithSuppliedValues', 'benchDefaultOperationFactory',
        'benchConfiguredOperationFactory', 'benchReusableUuidGenerator', 'benchFreshUuidGenerator',
        'benchUtcClock', 'benchDefaultResult', 'benchExplicitResult',
        'benchDefaultEventAndFirstStop', 'benchConfiguredEventAndFirstStop',
    ),
];

$pending = [];
foreach ($expected as $class => $subjects) {
    foreach ($subjects as $subject => $sets) {
        foreach ($sets as $set) {
            $pending["$class/$subject/$set"] = true;
        }
    }
}

$columns = null;
foreach (preg_split('/\R/', $report) as $line) {
    $line = trim($line);
    if (!str_starts_with($line, '|') || !str_ends_with($line, '|')) {
        continue;
    }

    $parts = array_map('trim', explode('|', substr($line, 1, -1)));
    if ($parts[0] === 'benchmark') {
        $columns = $parts;
        if (array_diff(['benchmark', 'subject', 'set', 'revs', 'its', 'mode'], $columns) !== []) {
            throw new RuntimeException('The report is missing required benchmark columns.');
        }
        continue;
    }
    if ($columns === null || count($parts) !== count($columns)) {
        throw new RuntimeException('The benchmark report contains an invalid result row.');
    }

    $row = array_combine($columns, $parts);
    $scenario = $row['benchmark'] . '/' . $row['subject'] . '/' . $row['set'];
    if (!isset($pending[$scenario])) {
        throw new RuntimeException("Unexpected or duplicate benchmark scenario $scenario.");
    }
    if (!ctype_digit($row['revs']) || (int) $row['revs'] < 1 || !ctype_digit($row['its']) || (int) $row['its'] < 1
        || preg_match('/\A((?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d+)?)\s*(ns|μs|µs|us|ms|s)\z/uD', $row['mode'], $match) !== 1
    ) {
        throw new RuntimeException("No usable measurement for benchmark scenario $scenario.");
    }
    $measurement = (float) str_replace(',', '', $match[1]);
    if ($measurement <= 0.0 || !is_finite($measurement)) {
        throw new RuntimeException("Invalid timing for benchmark scenario $scenario.");
    }
    unset($pending[$scenario]);
}
if ($pending !== []) {
    throw new RuntimeException('Missing benchmark scenarios: ' . implode(', ', array_keys($pending)));
}

echo "All expected benchmark scenarios were measured.\n";
