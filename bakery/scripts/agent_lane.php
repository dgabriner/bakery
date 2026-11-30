<?php
/**
 * Claim, list, and release a three-agent lane.
 *
 *   php scripts/agent_lane.php list --json
 *   php scripts/agent_lane.php claim --tool=claude --branch=claude/the-loop --mission="Close the stop photo" --files=driver.php
 *   php scripts/agent_lane.php claim --tool=codex --branch=codex/schema-note --mission="Reserve a migration" --files=database/schema --schema --schema-slug=note
 *   php scripts/agent_lane.php release --branch=claude/the-loop
 *
 * Writes docs/agent_lanes.json. Set BAKERY_AGENT_LANES to use another file.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

define('ACCESS_ALLOWED', true);
require_once dirname(__DIR__) . '/includes/agent_lanes.php';

$command = '';
$asJson = false;
$raw = ['files' => []];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--json') {
        $asJson = true;
        continue;
    }
    if ($arg === '--schema') {
        $raw['reserve_schema'] = true;
        continue;
    }
    if ($arg === '--staging') {
        $raw['staging'] = true;
        continue;
    }
    if (strpos($arg, '--') === 0 && strpos($arg, '=') !== false) {
        [$key, $value] = explode('=', substr($arg, 2), 2);
        if ($key === 'files') {
            $raw['files'] = $value === '' ? [] : explode(',', $value);
            continue;
        }
        $raw[str_replace('-', '_', $key)] = $value;
        continue;
    }
    if ($command === '' && $arg !== '' && $arg[0] !== '-') {
        $command = $arg;
    }
}

function agent_lane_emit(array $payload, bool $asJson, bool $ok): void
{
    if ($asJson) {
        echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    } else {
        echo ($ok ? "ok\n" : "refused\n");
        foreach ($payload['conflicts'] ?? [] as $conflict) {
            echo $conflict . PHP_EOL;
        }
        if (!empty($payload['lane']['schema_id'])) {
            echo 'schema ' . $payload['lane']['schema_id'] . PHP_EOL;
        }
        if (!empty($payload['lane']['branch'])) {
            echo $payload['lane']['branch'] . PHP_EOL;
        }
    }
    exit($ok ? 0 : 1);
}

try {
    $board = bakery_agent_lanes_read();
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}

if ($command === 'list') {
    echo json_encode($board, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit(0);
}

if ($command === 'release') {
    $result = bakery_agent_lanes_release($board, (string)($raw['branch'] ?? ''));
    if ($result['ok']) {
        bakery_agent_lanes_write($result['board']);
    }
    agent_lane_emit($result, $asJson, $result['ok']);
}

if ($command === 'check' || $command === 'claim') {
    $result = bakery_agent_lanes_claim($board, $raw, bakery_schema_migration_ids_from_dir());
    if ($command === 'claim' && $result['ok']) {
        bakery_agent_lanes_write($result['board']);
    }
    agent_lane_emit($result, $asJson, $result['ok']);
}

fwrite(STDERR, "Use list, check, claim, or release.\n");
exit(1);
