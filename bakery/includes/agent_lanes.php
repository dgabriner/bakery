<?php
/**
 * Shared lane board for Grok, Codex, and Claude Code.
 *
 * V2 appended a claim and did not look at the others. Two tools could reserve
 * the same schema number. V3 refuses that, plus overlapping files and a second
 * Staging writer. The board is docs/agent_lanes.json so a push is the lock the
 * other tools can see. Homebase on the laptop is not.
 */
if (!defined('ACCESS_ALLOWED')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/schema_migration_numbers.php';

/** @return list<string> */
function bakery_agent_lane_tools(): array
{
    return ['grok', 'cursor', 'codex', 'claude'];
}

/** @return array<string, list<string>> */
function bakery_agent_lane_branch_prefixes(): array
{
    return [
        'grok' => ['grok/'],
        'cursor' => ['cursor/', 'grok/'],
        'codex' => ['codex/'],
        'claude' => ['claude/'],
    ];
}

/** @return list<string> */
function bakery_agent_lane_hot_files(): array
{
    return [
        'lang/en.php',
        'lang/es.php',
        'includes/agent_work_map.php',
        'includes/nav.php',
        'includes/navigation_catalog.php',
        'includes/auth.php',
        'scripts/deploy_manifest.ps1',
        'includes/header.php',
        'includes/config.php',
    ];
}

function bakery_agent_lanes_default_board(): array
{
    return ['version' => 3, 'lanes' => []];
}

function bakery_agent_lanes_path(): string
{
    $override = getenv('BAKERY_AGENT_LANES');
    if (is_string($override) && $override !== '') {
        return $override;
    }
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'agent_lanes.json';
}

function bakery_agent_lanes_normalize_file(string $path): string
{
    $path = str_replace('\\', '/', trim($path));
    if (strpos($path, './') === 0) {
        $path = substr($path, 2);
    }
    if (strpos($path, 'bakery/') === 0) {
        $path = substr($path, 7);
    }
    return $path;
}

function bakery_agent_lanes_read(?string $path = null): array
{
    $path = $path ?? bakery_agent_lanes_path();
    if (!is_file($path)) {
        return bakery_agent_lanes_default_board();
    }
    $raw = file_get_contents($path);
    $decoded = json_decode($raw === false ? '' : $raw, true);
    if (!is_array($decoded) || !isset($decoded['lanes']) || !is_array($decoded['lanes'])) {
        throw new RuntimeException('Lane board is not a JSON object with a lanes array: ' . $path);
    }
    $decoded['version'] = (int)($decoded['version'] ?? 3);
    return $decoded;
}

function bakery_agent_lanes_write(array $board, ?string $path = null): void
{
    $path = $path ?? bakery_agent_lanes_path();
    $json = json_encode($board, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        throw new RuntimeException('Could not encode the lane board.');
    }
    if (file_put_contents($path, $json . "\n") === false) {
        throw new RuntimeException('Could not write the lane board: ' . $path);
    }
}

/**
 * V2: append the lane. This is the upgrade past a prose agreement, and it
 * still lets two tools hold the same schema number.
 *
 * @param array<string, mixed> $lane
 */
function bakery_agent_lanes_v2_claim(array $board, array $lane): array
{
    $board['version'] = 2;
    $lane['status'] = 'open';
    $board['lanes'][] = $lane;
    return $board;
}

/** @return list<array<string, mixed>> */
function bakery_agent_lanes_open(array $board): array
{
    $open = [];
    foreach ($board['lanes'] ?? [] as $lane) {
        if (is_array($lane) && ($lane['status'] ?? '') === 'open') {
            $open[] = $lane;
        }
    }
    return $open;
}

/** @return list<string> */
function bakery_agent_lanes_open_schema_ids(array $board): array
{
    $ids = [];
    foreach (bakery_agent_lanes_open($board) as $lane) {
        $id = (string)($lane['schema_id'] ?? '');
        if ($id !== '') {
            $ids[] = $id;
        }
    }
    return $ids;
}

/**
 * @param array<string, mixed> $raw
 * @return array{errors: list<string>, lane: array<string, mixed>}
 */
function bakery_agent_lanes_prepare(array $raw): array
{
    $errors = [];
    $tool = strtolower(trim((string)($raw['tool'] ?? '')));
    $branch = trim((string)($raw['branch'] ?? ''));
    $mission = trim((string)($raw['mission'] ?? ''));
    $prefixes = bakery_agent_lane_branch_prefixes();
    if (!in_array($tool, bakery_agent_lane_tools(), true)) {
        $errors[] = 'tool must be grok, cursor, codex, or claude';
    }
    $prefixOk = false;
    foreach ($prefixes[$tool] ?? [] as $prefix) {
        if (strpos($branch, $prefix) === 0 && strlen($branch) > strlen($prefix)) {
            $prefixOk = true;
        }
    }
    if (!$prefixOk) {
        $errors[] = 'branch must start with the tool prefix';
    }
    if ($mission === '') {
        $errors[] = 'mission is required';
    }
    $files = [];
    foreach ((array)($raw['files'] ?? []) as $file) {
        $file = bakery_agent_lanes_normalize_file((string)$file);
        if ($file === '' || strpos($file, '..') !== false) {
            $errors[] = 'file path is empty or walks upward';
            continue;
        }
        $files[$file] = $file;
    }
    if ($files === []) {
        $errors[] = 'name at least one file';
    }
    $slug = strtolower(trim((string)($raw['schema_slug'] ?? '')));
    if ($slug === '') {
        $slug = substr($branch, (int)strpos($branch, '/') + 1);
    }
    $slug = (string)preg_replace('/[^a-z0-9_]+/', '_', str_replace('-', '_', $slug));
    $slug = trim($slug, '_');
    $lane = [
        'tool' => $tool,
        'branch' => $branch,
        'mission' => $mission,
        'files' => array_values($files),
        'schema_id' => null,
        'staging' => !empty($raw['staging']),
        'status' => 'open',
        'claimed_at' => gmdate('c'),
    ];
    return ['errors' => $errors, 'lane' => $lane, 'schema_slug' => $slug, 'reserve_schema' => !empty($raw['reserve_schema'])];
}

/**
 * @param list<string> $diskIds
 * @param array<string, mixed> $raw
 * @return array{ok: bool, board: array, conflicts: list<string>, lane: ?array}
 */
function bakery_agent_lanes_claim(array $board, array $raw, array $diskIds = []): array
{
    $prepared = bakery_agent_lanes_prepare($raw);
    $conflicts = $prepared['errors'];
    $proposal = $prepared['lane'];
    $others = [];
    foreach (bakery_agent_lanes_open($board) as $lane) {
        if (($lane['tool'] ?? '') === $proposal['tool'] && ($lane['branch'] ?? '') === $proposal['branch']) {
            continue;
        }
        $others[] = $lane;
    }
    foreach ($others as $lane) {
        if (($lane['branch'] ?? '') === $proposal['branch']) {
            $conflicts[] = 'branch is already open: ' . $proposal['branch'];
        }
        $shared = array_intersect($proposal['files'], array_map('bakery_agent_lanes_normalize_file', (array)($lane['files'] ?? [])));
        foreach ($shared as $file) {
            $conflicts[] = 'file is already claimed: ' . $file;
        }
        if ($proposal['staging'] && !empty($lane['staging'])) {
            $conflicts[] = 'staging writer is already ' . ($lane['tool'] ?? '') . ' on ' . ($lane['branch'] ?? '');
        }
    }
    if ($prepared['reserve_schema'] && $conflicts === []) {
        $ids = $diskIds;
        foreach ($others as $lane) {
            if (!empty($lane['schema_id'])) {
                $ids[] = (string)$lane['schema_id'];
            }
        }
        try {
            $proposal['schema_id'] = bakery_schema_next_migration_id((string)$prepared['schema_slug'], $ids);
        } catch (InvalidArgumentException $e) {
            $conflicts[] = $e->getMessage();
        }
    }
    if ($conflicts !== []) {
        return ['ok' => false, 'board' => $board, 'conflicts' => $conflicts, 'lane' => null];
    }
    $replaced = false;
    foreach ($board['lanes'] as $i => $lane) {
        if (!is_array($lane) || ($lane['status'] ?? '') !== 'open') {
            continue;
        }
        if (($lane['tool'] ?? '') === $proposal['tool'] && ($lane['branch'] ?? '') === $proposal['branch']) {
            $board['lanes'][$i] = $proposal;
            $replaced = true;
            break;
        }
    }
    if (!$replaced) {
        $board['lanes'][] = $proposal;
    }
    $board['version'] = 3;
    return ['ok' => true, 'board' => $board, 'conflicts' => [], 'lane' => $proposal];
}

/**
 * @return array{ok: bool, board: array, conflicts: list<string>}
 */
function bakery_agent_lanes_release(array $board, string $branch): array
{
    $branch = trim($branch);
    $found = false;
    foreach ($board['lanes'] as $i => $lane) {
        if (!is_array($lane) || ($lane['status'] ?? '') !== 'open') {
            continue;
        }
        if (($lane['branch'] ?? '') === $branch) {
            $board['lanes'][$i]['status'] = 'released';
            $board['lanes'][$i]['released_at'] = gmdate('c');
            $found = true;
        }
    }
    if (!$found) {
        return ['ok' => false, 'board' => $board, 'conflicts' => ['no open lane for ' . $branch]];
    }
    $board['version'] = 3;
    return ['ok' => true, 'board' => $board, 'conflicts' => []];
}
