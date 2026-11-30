<?php

declare(strict_types=1);

namespace SkeletonInitializer;

use InvalidArgumentException;
use ParseError;
use RuntimeException;
use stdClass;
use Throwable;

const OWNER = 'yaleksandr89';
const SKELETON = 'php-project-skeleton';
const MAP = 'tools/initialization-map.json';
const FUNDING = '.github/FUNDING.yml';
const MAX_CONTENT = 65536;
const MAX_MAP = 262144;
const OPTIONS = ['owner', 'repo', 'package', 'namespace', 'display', 'description', 'branch'];
const PATHS = [
    '.github/CONTRIBUTING.md',
    '.github/ISSUE_TEMPLATE/bug_report.yml',
    '.github/ISSUE_TEMPLATE/config.yml',
    '.github/ISSUE_TEMPLATE/feature_request.yml',
    '.github/SECURITY.md',
    '.github/workflows/ci.yml',
    '.php-cs-fixer.dist.php',
    'AGENTS.md',
    'README.md',
    'docs/langs/de/CONTRIBUTING.md',
    'docs/langs/de/README.md',
    'docs/langs/de/SECURITY.md',
    'docs/langs/de/getting-started.md',
    'docs/langs/en/CONTRIBUTING.md',
    'docs/langs/en/README.md',
    'docs/langs/en/SECURITY.md',
    'docs/langs/en/getting-started.md',
    'docs/langs/es/CONTRIBUTING.md',
    'docs/langs/es/README.md',
    'docs/langs/es/SECURITY.md',
    'docs/langs/es/getting-started.md',
    'docs/langs/fr/CONTRIBUTING.md',
    'docs/langs/fr/README.md',
    'docs/langs/fr/SECURITY.md',
    'docs/langs/fr/getting-started.md',
    'docs/langs/ru/getting-started.md',
    'docs/langs/zh/CONTRIBUTING.md',
    'docs/langs/zh/README.md',
    'docs/langs/zh/SECURITY.md',
    'docs/langs/zh/getting-started.md',
    'phpstan.neon.dist',
    'phpunit.xml.dist',
    'src/Example.php',
    'tests/ExampleTest.php',
];

/**
 * @param list<string> $arguments
 * @return array{array<string, string>, bool}
 */
function parseOptions(array $arguments): array
{
    $values = [];
    $apply = false;
    foreach ($arguments as $argument) {
        if ($argument === '--apply' && !$apply) {
            $apply = true;
            continue;
        }

        if (preg_match('/\A--([a-z]+)=(.{1,512})\z/sD', $argument, $parts) !== 1) {
            throw new InvalidArgumentException('Invalid or duplicate option. See --help.');
        }

        [, $name, $value] = $parts;
        if (!in_array($name, OPTIONS, true) || isset($values[$name])) {
            throw new InvalidArgumentException('Unknown or duplicate option. See --help.');
        }

        $values[$name] = $value;
    }

    return [$values, $apply];
}

function help(): void
{
    echo <<<'HELP'
        Usage:
          php tools/initialize.php
          php tools/initialize.php --help
          php tools/initialize.php --repo=SLUG --description=TEXT [options] [--apply]

        No arguments starts interactive mode. Enter yes at the final prompt to apply.
        Options without --apply only preview. Blank confirmation, no or EOF declines.

        --owner        GitHub owner (default yaleksandr89), up to 39 ASCII letters,
                       digits and single internal hyphens. Normalized to lowercase.
        --repo         Required repository slug, up to 100 bytes, without a .git suffix.
        --package      Composer project name (default lowercase owner/repo).
                       At most 100 bytes per part. Slugs use lowercase ASCII letters and
                       digits with single internal hyphens, underscores or dots.
        --namespace    PHP namespace, up to 200 bytes, with ASCII identifiers and
                       literal backslash separators. Defaults to StudlyOwner\StudlyRepo
                       (Yaleksandr for yaleksandr89). Override an invalid default.
        --display      Markdown heading text, up to 120 bytes, using ASCII letters,
                       digits, spaces, dots, underscores and hyphens. Defaults to
                       the repository slug with word separators expanded to spaces.
        --description  Required English description, up to 512 bytes of printable UTF-8.
        --branch       Default master, up to 100 bytes, starting with a letter,
                       digit or underscore. Uses ASCII letters, digits, underscores, hyphens
                       and dots. No trailing dot, consecutive dots, .lock suffix
                       or ambiguous Git ref names.

        Use a pristine template copy before installing vendor dependencies.
        The original project template identities are reserved.
        HELP;
    echo PHP_EOL;
}

function prompt(string $label, bool $confirmation = false): string
{
    echo $label . ': ';
    $line = fgets(STDIN, 515);
    if ($line === false) {
        if ($confirmation && feof(STDIN)) {
            return '';
        }

        throw new InvalidArgumentException('Incomplete interactive input.');
    }

    if (!str_ends_with($line, "\n")) {
        if ($confirmation && feof(STDIN)) {
            return '';
        }

        throw new InvalidArgumentException('Incomplete or too long interactive input.');
    }

    $value = substr($line, 0, -1);
    if (str_ends_with($value, "\r")) {
        $value = substr($value, 0, -1);
    }

    return $value;
}

/** @return array<string, string> */
function interactiveOptions(): array
{
    $labels = [
        'owner' => 'GitHub owner [yaleksandr89]',
        'repo' => 'Repository slug (required)',
        'package' => 'Composer project name [owner/repo]',
        'namespace' => 'Namespace [derived from owner and repository]',
        'display' => 'Display name [derived from repository]',
        'description' => 'English description (required)',
        'branch' => 'Default branch [master]',
    ];
    $values = [];
    foreach ($labels as $name => $label) {
        $value = prompt($label);
        if ($value !== '') {
            $values[$name] = $value;
        }
    }

    return $values;
}

function words(string $slug): string
{
    return ucwords(str_replace(['-', '_', '.'], ' ', $slug));
}

function validNamespace(string $namespace): bool
{
    if (strlen($namespace) > 200 || preg_match('/\A[A-Za-z_][A-Za-z_0-9]*(?:\\\\[A-Za-z_][A-Za-z_0-9]*)*\z/D', $namespace) !== 1) {
        return false;
    }

    try {
        $tokens = token_get_all('<?php namespace ' . $namespace . '; new ' . $namespace . '\\Example();', TOKEN_PARSE);
    } catch (ParseError) {
        return false;
    }

    return ($tokens[3][1] ?? null) === $namespace && strcasecmp(explode('\\', $namespace, 2)[0], 'namespace') !== 0;
}

/**
 * @param array<string, string> $values
 * @return array{owner: string, repo: string, package: string, namespace: string, display: string, description: string, branch: string, url: string}
 */
function metadata(array $values): array
{
    $owner = $values['owner'] ?? OWNER;
    if (strlen($owner) > 39 || preg_match('/\A[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*\z/D', $owner) !== 1) {
        throw new InvalidArgumentException('Invalid GitHub owner.');
    }

    $owner = strtolower($owner);
    $repo = $values['repo'] ?? '';
    $slug = '[a-z0-9]+(?:[-_.][a-z0-9]+)*';
    if (strlen($repo) > 100 || preg_match('~\A' . $slug . '\z~D', $repo) !== 1 || str_ends_with($repo, '.git')) {
        throw new InvalidArgumentException('A valid lowercase repository slug without a .git suffix is required.');
    }

    $package = $values['package'] ?? $owner . '/' . $repo;
    if (strlen($package) > 201 || preg_match('~\A(' . $slug . ')/(' . $slug . ')\z~D', $package, $parts) !== 1
        || strlen($parts[1]) > 100 || strlen($parts[2]) > 100) {
        throw new InvalidArgumentException('Invalid lowercase Composer project name (vendor/name).');
    }

    $prefix = $owner === OWNER ? 'Yaleksandr' : str_replace(' ', '', words($owner));
    $namespace = $values['namespace'] ?? $prefix . '\\' . str_replace(' ', '', words($repo));
    if (!validNamespace($namespace)) {
        throw new InvalidArgumentException('Invalid PHP namespace. Supply a valid --namespace override.');
    }

    $display = $values['display'] ?? words($repo);
    if (strlen($display) > 120 || $display !== trim($display)
        || preg_match('/\A[ A-Za-z0-9._-]*[A-Za-z0-9][ A-Za-z0-9._-]*\z/D', $display) !== 1) {
        throw new InvalidArgumentException('Invalid display name. Supply a valid --display override.');
    }

    $description = $values['description'] ?? '';
    if (strlen($description) > 512 || preg_match('/\A[^\p{C}\p{Zl}\p{Zp}]*[^\p{C}\p{Z}\s][^\p{C}\p{Zl}\p{Zp}]*\z/uD', $description) !== 1) {
        throw new InvalidArgumentException('A nonempty printable UTF-8 English description is required.');
    }

    $branch = $values['branch'] ?? 'master';
    if (preg_match('/\A[A-Za-z0-9_][A-Za-z0-9._-]{0,99}\z/D', $branch) !== 1
        || str_contains($branch, '..') || str_ends_with($branch, '.') || str_ends_with(strtolower($branch), '.lock')
        || preg_match('/\A(?:[0-9a-f]{40}|[0-9a-f]{64})\z/iD', $branch) === 1
        || in_array(strtoupper($branch), [
            'HEAD', 'FETCH_HEAD', 'ORIG_HEAD', 'MERGE_HEAD', 'CHERRY_PICK_HEAD',
            'REVERT_HEAD', 'REBASE_HEAD', 'BISECT_HEAD', 'AUTO_MERGE', 'MERGE_AUTOSTASH',
        ], true)) {
        throw new InvalidArgumentException('Invalid or ambiguous default branch.');
    }

    if ($repo === SKELETON || $package === OWNER . '/' . SKELETON
        || strcasecmp($namespace, 'Yaleksandr\\PhpProjectSkeleton') === 0) {
        throw new InvalidArgumentException('The original project template identities are reserved.');
    }

    $url = 'https://github.com/' . $owner . '/' . $repo;

    return compact('owner', 'repo', 'package', 'namespace', 'display', 'description', 'branch', 'url');
}

function pathSeparators(string $path): string
{
    return str_replace(DIRECTORY_SEPARATOR, '/', $path);
}

function checkNode(string $path, int $type): void
{
    clearstatcache(true);
    $stat = @lstat($path);
    $canonical = realpath($path);
    if ($stat === false || ($stat['mode'] & 0170000) !== $type || is_link($path)
        || $canonical === false || pathSeparators($canonical) !== $path) {
        throw new RuntimeException('Missing, linked or unsafe path: ' . $path);
    }
}

function checkedParent(string $root, string $relative): string
{
    $parent = $root;
    checkNode($parent, 0040000);

    // RU: Проверяем каждый компонент отдельно, в том числе вложенные junction в Windows.
    // EN: Check each component separately, including nested junctions on Windows.
    $parts = explode('/', $relative);
    array_pop($parts);
    foreach ($parts as $part) {
        $parent .= '/' . $part;
        checkNode($parent, 0040000);
    }

    return $parent;
}

/** @param int<1, max> $limit */
function readFileChecked(string $root, string $relative, int $limit = MAX_CONTENT): string
{
    checkedParent($root, $relative);
    $path = $root . '/' . $relative;
    checkNode($path, 0100000);
    $content = @file_get_contents($path, false, null, 0, $limit + 1);
    if ($content === false || strlen($content) > $limit) {
        throw new RuntimeException('Cannot read file within the size limit: ' . $relative);
    }

    return $content;
}

function verifyPreimage(string $root, string $relative, string $sha256): string
{
    $content = readFileChecked($root, $relative);
    if (!hash_equals($sha256, hash('sha256', $content))) {
        throw new RuntimeException('Original content differs: ' . $relative . '. Use a pristine, uninitialized template.');
    }

    return $content;
}

function rejectVendor(string $root): void
{
    checkNode($root, 0040000);
    $entries = @scandir($root);
    if ($entries === false) {
        throw new RuntimeException('Cannot inspect the template root.');
    }

    foreach ($entries as $entry) {
        if ($entry === 'vendor' || (DIRECTORY_SEPARATOR === '\\' && strcasecmp($entry, 'vendor') === 0)) {
            throw new RuntimeException('vendor already exists. Use a pristine template before installing dependencies.');
        }
    }
}

function validHash(mixed $value): bool
{
    return is_string($value) && preg_match('/\A[0-9a-f]{64}\z/D', $value) === 1;
}

/**
 * @param array{owner: string, repo: string, package: string, namespace: string, display: string, description: string, branch: string, url: string} $details
 * @return array<string, array{sha256: string, content: string|null}>
 */
function buildPlan(string $root, array $details): array
{
    rejectVendor($root);
    readFileChecked($root, 'tools/initialize.php');

    $map = json_decode(readFileChecked($root, MAP, MAX_MAP), false, 8, JSON_THROW_ON_ERROR);
    if (!$map instanceof stdClass || count(get_object_vars($map)) !== 4 || ($map->schema ?? null) !== 1
        || !is_string($map->composerSha256 ?? null) || !validHash($map->composerSha256)
        || !is_string($map->fundingSha256 ?? null) || !validHash($map->fundingSha256)
        || !($map->files ?? null) instanceof stdClass
        || count(get_object_vars($map->files)) !== count(PATHS)) {
        throw new RuntimeException('Invalid initialization map schema or file set.');
    }

    $composer = json_decode(verifyPreimage($root, 'composer.json', $map->composerSha256), false, 16, JSON_THROW_ON_ERROR);
    if (!$composer instanceof stdClass || ($composer->name ?? null) !== OWNER . '/' . SKELETON
        || property_exists($composer, 'version')) {
        throw new RuntimeException('Unexpected original Composer metadata.');
    }

    verifyPreimage($root, FUNDING, $map->fundingSha256);

    $tokens = [
        '@@DISPLAY@@' => $details['display'],
        '@@GITHUB_URL@@' => $details['url'],
        '@@BRANCH@@' => $details['branch'],
        '@@REPO@@' => $details['repo'],
        '@@PACKAGE@@' => $details['package'],
        '@@NAMESPACE@@' => $details['namespace'],
    ];
    $plan = [];
    foreach (PATHS as $relative) {
        $entry = $map->files->{$relative} ?? null;
        if (!$entry instanceof stdClass || count(get_object_vars($entry)) !== 2
            || !is_string($entry->sha256 ?? null) || !validHash($entry->sha256)
            || !is_string($entry->content ?? null) || $entry->content === ''
            || strlen($entry->content) > MAX_CONTENT || str_contains($entry->content, "\0")) {
            throw new RuntimeException('Invalid initialization map entry: ' . $relative);
        }

        verifyPreimage($root, $relative, $entry->sha256);
        $content = strtr($entry->content, $tokens);
        if (str_contains($content, '@@') || strlen($content) > MAX_CONTENT) {
            throw new RuntimeException('Unexpected token or oversized replacement: ' . $relative);
        }

        $plan[$relative] = ['sha256' => $entry->sha256, 'content' => $content];
    }

    $url = $details['url'];
    $composer->name = $details['package'];
    $composer->description = $details['description'];
    $composer->homepage = $url;
    $composer->keywords = ['php', 'composer'];
    $composer->support = [
        'issues' => $url . '/issues',
        'source' => $url,
        'forum' => $url . '/discussions',
        'security' => $url . '/security/policy',
    ];
    $composer->autoload = ['psr-4' => [$details['namespace'] . '\\' => 'src/']];
    $composer->{'autoload-dev'} = ['psr-4' => [$details['namespace'] . '\\Tests\\' => 'tests/']];
    if ($details['owner'] !== OWNER) {
        unset($composer->authors, $composer->funding);
        $plan[FUNDING] = ['sha256' => $map->fundingSha256, 'content' => null];
    }

    // RU: Публикуем composer.json последним, после остальных замен.
    // EN: Publish composer.json last, after the other replacements.
    $plan['composer.json'] = [
        'sha256' => $map->composerSha256,
        'content' => json_encode($composer, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
    ];

    return $plan;
}

/** @param resource $stream */
function writeReplacement($stream, string $relative, string $content): void
{
    $length = strlen($content);
    try {
        for ($offset = 0; $offset < $length; $offset += $written) {
            $written = @fwrite($stream, substr($content, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Cannot write temporary replacement for ' . $relative);
            }
        }

        if (!@fflush($stream)) {
            throw new RuntimeException('Cannot flush temporary replacement for ' . $relative);
        }
    } finally {
        if (!@fclose($stream)) {
            throw new RuntimeException('Cannot close temporary replacement for ' . $relative);
        }
    }
}

/** @param array<string, array{sha256: string, content: string|null}> $plan */
function applyPlan(string $root, array $plan): void
{
    $temporary = [];
    $changed = [];
    try {
        rejectVendor($root);
        foreach ($plan as $relative => $entry) {
            if ($entry['content'] === null) {
                continue;
            }

            $parent = checkedParent($root, $relative);
            $temp = $parent . '/.initialize-' . bin2hex(random_bytes(16)) . '.tmp';
            $stream = @fopen($temp, 'xb');
            if ($stream === false) {
                throw new RuntimeException('Cannot create temporary replacement for ' . $relative);
            }

            $temporary[$relative] = $temp;
            writeReplacement($stream, $relative, $entry['content']);
        }

        foreach ($plan as $relative => $entry) {
            verifyPreimage($root, $relative, $entry['sha256']);
            $target = $root . '/' . $relative;
            if ($entry['content'] === null) {
                if (!@unlink($target)) {
                    throw new RuntimeException('Cannot remove ' . $relative);
                }
            } else {
                $temp = $temporary[$relative];
                checkNode($temp, 0100000);
                if (!@rename($temp, $target)) {
                    throw new RuntimeException('Cannot replace ' . $relative);
                }

                unset($temporary[$relative]);
            }

            $changed[] = $relative;
        }
    } catch (Throwable $failure) {
        $cleanupFailures = [];
        foreach ($temporary as $relative => $temp) {
            try {
                checkedParent($root, $relative);
                checkNode($temp, 0100000);
                if (!@unlink($temp)) {
                    throw new RuntimeException('Cannot remove temporary file: ' . $temp);
                }
            } catch (Throwable $cleanupFailure) {
                $cleanupFailures[] = $cleanupFailure->getMessage();
            }
        }

        $pending = array_diff(array_keys($plan), $changed);
        $cleanup = $cleanupFailures === [] ? 'complete' : implode('; ', $cleanupFailures);
        throw new RuntimeException(
            $failure->getMessage() . "\nChanged: " . ($changed === [] ? '(none)' : implode(', ', $changed))
            . "\nPending: " . implode(', ', $pending) . "\nTemporary file cleanup: " . $cleanup,
            0,
            $failure,
        );
    }
}

/** @param list<string> $arguments */
function run(array $arguments): int
{
    if ($arguments === ['--help']) {
        help();

        return 0;
    }

    $interactive = $arguments === [];
    [$values, $apply] = $interactive ? [interactiveOptions(), false] : parseOptions($arguments);
    $details = metadata($values);
    $canonical = realpath(dirname(__DIR__));
    if ($canonical === false) {
        throw new RuntimeException('Cannot resolve the template root.');
    }

    $root = pathSeparators($canonical);
    $plan = buildPlan($root, $details);

    echo "Initialization plan\n";
    foreach ($details as $name => $value) {
        echo '  ' . ucfirst($name) . ': ' . $value . PHP_EOL;
    }

    foreach ($plan as $relative => $entry) {
        echo ($entry['content'] === null ? '  Remove ' : '  Replace ') . $relative . PHP_EOL;
    }

    echo "After applying, refresh composer.lock on PHP 8.5 before the first derived check.\n";
    if ($details['owner'] !== OWNER) {
        echo "Review the new owner's author and funding metadata and preserve MIT attribution.\n";
    }

    echo "Review removal of the template tools and any template cover through Git.\n";
    if ($interactive) {
        $apply = prompt('Type yes to apply', true) === 'yes';
    }

    if (!$apply) {
        echo "No files changed.\n";

        return 0;
    }

    if ($interactive && buildPlan($root, $details) !== $plan) {
        throw new RuntimeException('The initialization plan changed after preview.');
    }

    applyPlan($root, $plan);
    echo "Initialization applied.\n";

    return 0;
}

if (PHP_SAPI === 'cli' && isset($argv)) {
    try {
        exit(run(array_slice($argv, 1)));
    } catch (Throwable $failure) {
        fwrite(STDERR, 'Initialization failed: ' . $failure->getMessage() . PHP_EOL);
        exit(1);
    }
}
