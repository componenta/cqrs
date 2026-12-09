<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$package = $argv[1] ?? '';
$workspace = $argv[2] ?? '';
$profile = $argv[3] ?? 'default';
$releases = json_decode(file_get_contents(__DIR__ . '/external-packages.json'), true, flags: JSON_THROW_ON_ERROR);
$cqrsVersion = '5.0.0';
$minimums = [
    'cqrs-lock' => ['symfony/lock' => '8.1.0'],
    'cqrs-transaction-cycle' => ['cycle/database' => '2.15.0'],
    'cqrs-transport-console' => ['symfony/console' => '7.4.0'],
    'cqrs-transport-cycle' => ['cycle/database' => '2.21.0'],
];

if ($profile !== 'default' && ($profile !== 'minimum' || !isset($minimums[$package]))) {
    throw new InvalidArgumentException('Unsupported compatibility profile.');
}
if ((!isset($releases[$package]) && $package !== 'cqrs-app-integration') || !is_dir($workspace)) {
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

function checkoutRelease(string $package, array $release, string $directory): void
{
    command(['git', 'init', '-q', $directory], dirname($directory));
    command(['git', 'remote', 'add', 'origin', 'https://github.com/componenta/' . $package . '.git'], $directory);
    command(['git', 'fetch', '--depth=1', '--no-tags', 'origin', 'refs/tags/' . $release['tag']], $directory);
    command(['git', 'checkout', '-q', '--detach', 'FETCH_HEAD'], $directory);
    if (trim((string) file_get_contents($directory . '/.git/HEAD')) !== $release['reference']) {
        throw new RuntimeException('Unexpected revision for ' . $package . ' ' . $release['tag']);
    }
    echo 'Testing ', $package, ' ', $release['tag'], ' ', $release['reference'], PHP_EOL;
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

function withCqrsCheckout(array $manifest, string $root, string $version): array
{
    $manifest['repositories'] = [[
        'type' => 'path',
        'url' => $root,
        'options' => ['symlink' => false, 'versions' => ['componenta/cqrs' => $version]],
    ]];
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

function verifyStableGraph(string $directory, string $root, string $version): array
{
    $lock = readJson($directory . '/composer.lock');
    if ($lock['minimum-stability'] !== 'stable' || $lock['stability-flags'] !== [] || $lock['aliases'] !== []) {
        throw new RuntimeException('Expected an unaliased stable dependency lock.');
    }
    $packages = array_column([...$lock['packages'], ...$lock['packages-dev']], null, 'name');
    $cqrs = $packages['componenta/cqrs'] ?? [];
    if (($cqrs['version'] ?? null) !== $version
        || ($cqrs['dist']['type'] ?? null) !== 'path'
        || realpath($cqrs['dist']['url'] ?? '') !== $root) {
        throw new RuntimeException('Expected the CQRS checkout under test.');
    }
    foreach ($packages as $name => $package) {
        if (preg_match('/\Av?\d+(?:\.\d+){1,3}(?:\+[A-Za-z0-9.-]+)?\z/', $package['version']) !== 1) {
            throw new RuntimeException('Expected a stable version of ' . $name);
        }
        if ($name !== 'componenta/cqrs' && str_starts_with($name, 'componenta/')) {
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

function runApplicationIntegration(string $root, string $workspace, array $release, string $version): void
{
    $app = $workspace . '/cqrs-app';
    checkoutRelease('cqrs-app', $release, $app);
    $target = $app . '/integration';
    $manifest = withCqrsCheckout(readJson($target . '/composer.json'), $root, $version);
    if ($release['tag'] === 'v6.0.0') {
        // The released application test fixture requires Iterator 2 and still lists Filter 2.
        $manifest['require']['componenta/filter'] = '^3.0';
    }
    writeManifest($target, $manifest);

    installTestGraph($target, withoutScripts: true);
    $packages = verifyStableGraph($target, $root, $version);
    if (($packages['componenta/cqrs-app']['dist']['reference'] ?? null) !== $release['reference']) {
        throw new RuntimeException('The application suite and its installed release must use the same revision.');
    }

    // The application suite expects direct Componenta dependencies in sibling
    // directories. Use the already resolved source and release archives there.
    foreach (array_keys($manifest['require']) as $name) {
        if (!str_starts_with($name, 'componenta/')) {
            continue;
        }
        $installed = $target . '/vendor/' . $name;
        $short = substr($name, strlen('componenta/'));
        $fixture = $workspace . '/' . $short;
        $archive = $short === 'cqrs-app' ? $workspace . '/installed-cqrs-app' : $fixture;
        if (!rename($installed, $archive) || !symlink($fixture, $installed)) {
            throw new RuntimeException('Cannot arrange the integration fixture for ' . $name);
        }
    }

    command(['composer', 'test'], $target);
    command(['composer', 'audit', '--locked', '--no-dev', '--no-interaction'], $target);
    echo "Cross-package application integration passed.\n";
}

if ($package === 'cqrs-app-integration') {
    runApplicationIntegration($root, $workspace, $releases['cqrs-app'], $cqrsVersion);
    exit(0);
}

$target = $workspace . '/package';
checkoutRelease($package, $releases[$package], $target);
command(['composer', 'validate', '--strict'], $target);
$manifest = withCqrsCheckout(readJson($target . '/composer.json'), $root, $cqrsVersion);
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
$packages = verifyStableGraph($target, $root, $cqrsVersion);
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
