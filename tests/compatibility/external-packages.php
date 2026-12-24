<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$package = $argv[1] ?? '';
$workspace = $argv[2] ?? '';
$profile = $argv[3] ?? 'default';
$pins = json_decode(file_get_contents(__DIR__ . '/external-packages.json'), true, flags: JSON_THROW_ON_ERROR);
$cqrsVersion = '5.0.2';
$minimums = [
    'cqrs-lock' => ['componenta/lock' => '2.0.0'],
    'cqrs-transaction-cycle' => ['cycle/database' => '2.24.1'],
    'cqrs-queue' => ['componenta/queue' => '1.1.0'],
];

if ($profile !== 'default' && ($profile !== 'minimum' || !isset($minimums[$package]))) {
    throw new InvalidArgumentException('Unsupported compatibility profile.');
}
if (((!isset($pins[$package]) || $package === 'queue') && $package !== 'cqrs-app-integration') || !is_dir($workspace)) {
    throw new InvalidArgumentException('Select one supported package and an existing scratch directory.');
}
$workspace = realpath($workspace);
if ($workspace === false || scandir($workspace) !== ['.', '..']) {
    throw new InvalidArgumentException('The scratch directory must be empty.');
}

function command(array $arguments, string $directory, bool $allowFailure = false): int
{
    echo '$ ', implode(' ', array_map('escapeshellarg', $arguments)), PHP_EOL;
    $process = proc_open($arguments, [STDIN, STDOUT, STDERR], $pipes, $directory);
    if (!is_resource($process)) {
        throw new RuntimeException('Failed to start ' . $arguments[0]);
    }
    $exit = proc_close($process);
    if ($exit !== 0 && !$allowFailure) {
        throw new RuntimeException('Command failed: ' . $arguments[0] . ' (exit ' . $exit . ')');
    }
    return $exit;
}

function checkoutPinnedPackage(string $package, array $pin, string $directory): void
{
    $reference = $pin['reference'];
    if (preg_match('/\A[a-f0-9]{40}\z/', $reference) !== 1) {
        throw new RuntimeException('Expected a full pinned revision for ' . $package);
    }

    $ref = isset($pin['tag']) ? 'refs/tags/' . $pin['tag'] : $reference;
    command(['git', 'init', '-q', $directory], dirname($directory));
    command(['git', 'remote', 'add', 'origin', 'https://github.com/componenta/' . $package . '.git'], $directory);
    command(['git', 'fetch', '--depth=1', '--no-tags', 'origin', $ref], $directory);
    command(['git', 'checkout', '-q', '--detach', 'FETCH_HEAD'], $directory);
    if (trim((string) file_get_contents($directory . '/.git/HEAD')) !== $reference) {
        throw new RuntimeException('Unexpected revision for ' . $package . ' ' . $ref);
    }
    echo 'Pinned ', $package, ' ', $pin['tag'] ?? $pin['preview'], ' ', $reference, PHP_EOL;
}

function readJson(string $path): array
{
    return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
}

function writeManifest(string $directory, array $manifest): void
{
    $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
    if (file_put_contents($directory . '/composer.json', $json) !== strlen($json)) {
        throw new RuntimeException('Cannot write scratch manifest.');
    }
}

function withPinnedSources(array $manifest, array $sources): array
{
    $manifest['repositories'] = [];
    foreach ($sources as $name => $source) {
        $manifest['repositories'][] = [
            'type' => 'path',
            'url' => $source['path'],
            'options' => ['symlink' => false, 'versions' => [$name => $source['version']]],
        ];

        if (isset($source['reference'])) {
            $section = isset($manifest['require'][$name]) ? 'require' : 'require-dev';
            $constraint = $manifest[$section][$name] ?? null;
            if (!is_string($constraint)) {
                throw new RuntimeException('A pinned preview must target a direct dependency: ' . $name);
            }
            if (!str_ends_with($constraint, '@dev')) {
                $manifest[$section][$name] = $constraint . '@dev';
            }
        }
    }

    return $manifest;
}

/**
 * The PHP 8.6 lane uses Pest without ParaTest's parallel runner.
 * Its production platform check and Composer audit still apply.
 */
function installTestGraph(string $directory, bool $withoutScripts = false): void
{
    $arguments = ['composer', 'update', '--with-all-dependencies', '--no-interaction', '--prefer-dist', '--no-progress'];
    if ($withoutScripts) {
        $arguments[] = '--no-scripts';
    }
    if (PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 6) {
        echo "Experimental PHP 8.6 non-parallel test graph: relaxing PHP upper bounds for dependency resolution only.\n";
        $arguments[] = '--ignore-platform-req=php+';
    }
    command($arguments, $directory);
    command(['composer', 'check-platform-reqs', '--no-dev'], $directory);
}

function verifyDependencyGraph(string $directory, array $sources): array
{
    $lock = readJson($directory . '/composer.lock');
    $previews = array_filter($sources, static fn (array $source): bool => isset($source['reference']));
    $flags = $lock['stability-flags'];
    if ($lock['minimum-stability'] !== 'stable' || $lock['aliases'] !== []
        || array_diff_key($flags, $previews) !== [] || array_diff_key($previews, $flags) !== []) {
        throw new RuntimeException('Expected stable packages and only explicitly pinned preview dependencies.');
    }
    $packages = array_column([...$lock['packages'], ...$lock['packages-dev']], null, 'name');
    foreach ($sources as $name => $source) {
        $package = $packages[$name] ?? [];
        $dist = $package['dist'] ?? [];
        if (($package['version'] ?? null) !== $source['version']
            || ($dist['type'] ?? null) !== 'path'
            || realpath($dist['url'] ?? '') !== $source['path']
            || (isset($source['reference']) && ($dist['reference'] ?? null) !== $source['reference'])) {
            throw new RuntimeException('Expected the pinned source under test: ' . $name);
        }
    }

    foreach ($packages as $name => $package) {
        if (str_starts_with($name, 'componenta/cqrs-transport')) {
            throw new RuntimeException('Retired transport in test graph: ' . $name);
        }
        if (isset($sources[$name])) {
            continue;
        }
        if (preg_match('/\Av?\d+(?:\.\d+){1,3}(?:\+[A-Za-z0-9.-]+)?\z/', $package['version']) !== 1) {
            throw new RuntimeException('Expected a stable version of ' . $name);
        }
        if (str_starts_with($name, 'componenta/')) {
            $dist = $package['dist'] ?? [];
            $reference = $dist['reference'] ?? '';
            if (($dist['type'] ?? null) !== 'zip'
                || !str_starts_with($dist['url'] ?? '', 'https://api.github.com/repos/componenta/')
                || preg_match('/\A[a-f0-9]{40}\z/', $reference) !== 1
                || $reference !== ($package['source']['reference'] ?? null)) {
                throw new RuntimeException('Expected a published Componenta archive for ' . $name);
            }
            echo $name, ' ', $package['version'], ' ', $reference, PHP_EOL;
        }
    }

    if (!str_starts_with(ltrim($packages['componenta/config']['version'] ?? '', 'v'), '4.')) {
        throw new RuntimeException('Expected Componenta Config 4.');
    }

    return $packages;
}

function runApplicationIntegration(string $workspace, array $sources): void
{
    $target = $sources['componenta/cqrs-app']['path'] . '/integration';
    $manifest = withPinnedSources(readJson($target . '/composer.json'), $sources);
    writeManifest($target, $manifest);

    installTestGraph($target, withoutScripts: true);
    verifyDependencyGraph($target, $sources);

    // The application suite expects direct Componenta dependencies in sibling
    // directories. Use the already resolved source and release archives there.
    foreach (array_keys($manifest['require']) as $name) {
        if (!str_starts_with($name, 'componenta/')) {
            continue;
        }
        $installed = $target . '/vendor/' . $name;
        $short = substr($name, strlen('componenta/'));
        $fixture = $workspace . '/' . $short;
        // The preview checkouts are already in their sibling directories.
        $archive = isset($sources[$name]['reference']) ? $workspace . '/installed-' . $short : $fixture;
        if (!rename($installed, $archive) || !symlink($fixture, $installed)) {
            throw new RuntimeException('Cannot arrange the integration fixture for ' . $name);
        }
    }

    command(['composer', 'test'], $target);
    command(['composer', 'audit', '--locked', '--no-dev', '--no-interaction'], $target);
    echo "Cross-package application integration passed.\n";
}

$dependencies = match ($package) {
    'cqrs-app-integration' => ['cqrs-app', 'cqrs-policy', 'cqrs-queue', 'queue'],
    'cqrs-policy' => ['cqrs-queue'],
    default => [],
};
$sources = ['componenta/cqrs' => ['path' => $root, 'version' => $cqrsVersion]];
foreach ($dependencies as $dependency) {
    $pin = $pins[$dependency];
    $path = $workspace . '/' . $dependency;
    checkoutPinnedPackage($dependency, $pin, $path);
    $sources['componenta/' . $dependency] = [
        'path' => realpath($path),
        'version' => $pin['preview'],
        'reference' => $pin['reference'],
    ];
}

if ($package === 'cqrs-app-integration') {
    runApplicationIntegration($workspace, $sources);
    exit(0);
}

$target = $workspace . '/package';
checkoutPinnedPackage($package, $pins[$package], $target);
command(['composer', 'validate', '--strict'], $target);
$manifest = withPinnedSources(readJson($target . '/composer.json'), $sources);
$minimum = $profile === 'minimum' ? $minimums[$package] : [];
foreach ($minimum as $dependency => $version) {
    if (!isset($manifest['require'][$dependency])) {
        throw new RuntimeException('Minimum version must target a direct production dependency: ' . $dependency);
    }
    echo 'Testing minimum ', $dependency, ' ', $version, PHP_EOL;
    $manifest['require'][$dependency] = $version;
}
writeManifest($target, $manifest);

installTestGraph($target);
$packages = verifyDependencyGraph($target, $sources);
foreach ($minimum as $dependency => $version) {
    if (ltrim($packages[$dependency]['version'] ?? '', 'v') !== $version) {
        throw new RuntimeException('Minimum version was not installed: ' . $dependency);
    }
}

$failed = [];
foreach ([
    ['composer', 'test'],
    ['composer', 'analyse'],
    ['composer', 'audit', '--locked', '--no-dev', '--no-interaction'],
] as $check) {
    if (command($check, $target, true) !== 0) {
        $failed[] = implode(' ', $check);
    }
}
if ($failed !== []) {
    throw new RuntimeException('Failed checks: ' . implode(', ', $failed));
}

require __DIR__ . '/external-negative-controls.php';
verifyExternalNegativeControls($package, $target);
echo 'External package acceptance passed: ', $package, PHP_EOL;
