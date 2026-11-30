<?php
/**
 * Three-agent lane board. No database.
 * Usage: php tests/run_agent_lane_tests.php
 */
define('ACCESS_ALLOWED', true);

require_once dirname(__DIR__) . '/includes/agent_lanes.php';

$failures = 0;

function lane_assert($label, $condition) {
    global $failures;
    if (!$condition) {
        echo "FAIL  $label\n";
        $failures++;
        return;
    }
    echo "PASS  $label\n";
}

$disk = ['116_production_day_crew'];
$claude = [
    'tool' => 'claude',
    'branch' => 'claude/photo',
    'mission' => 'Arrival photo',
    'files' => ['bakery/driver.php'],
    'reserve_schema' => true,
    'schema_slug' => 'photo',
];
$codex = [
    'tool' => 'codex',
    'branch' => 'codex/photo',
    'mission' => 'Same photo',
    'files' => ['driver.php'],
    'reserve_schema' => true,
    'schema_slug' => 'photo',
];

$v2 = bakery_agent_lanes_v2_claim(bakery_agent_lanes_default_board(), [
    'tool' => 'claude',
    'branch' => 'claude/photo',
    'schema_id' => '117_photo',
    'files' => ['driver.php'],
]);
$v2 = bakery_agent_lanes_v2_claim($v2, [
    'tool' => 'codex',
    'branch' => 'codex/photo',
    'schema_id' => '117_photo_again',
    'files' => ['driver.php'],
]);
lane_assert('v2 keeps two open claims on schema 117', count(bakery_agent_lanes_open($v2)) === 2);
lane_assert(
    'v2 does not notice the shared file or number',
    $v2['lanes'][0]['schema_id'] === '117_photo' && $v2['lanes'][1]['files'][0] === 'driver.php'
);

$first = bakery_agent_lanes_claim(bakery_agent_lanes_default_board(), $claude, $disk);
lane_assert('v3 first claim is accepted', $first['ok'] === true);
lane_assert('v3 skips 116 and reserves 117', ($first['lane']['schema_id'] ?? '') === '117_photo');
lane_assert('v3 strips the bakery/ prefix', in_array('driver.php', $first['lane']['files'], true));

$second = bakery_agent_lanes_claim($first['board'], $codex, $disk);
lane_assert('v3 refuses the overlapping file', $second['ok'] === false);
lane_assert(
    'v3 names the shared file',
    in_array('file is already claimed: driver.php', $second['conflicts'], true)
);
lane_assert('v3 does not append the refused lane', count(bakery_agent_lanes_open($second['board'])) === 1);

$otherFile = $codex;
$otherFile['files'] = ['pack_list.php'];
$reserved = bakery_agent_lanes_claim($first['board'], $otherFile, $disk);
lane_assert('v3 allows a disjoint file', $reserved['ok'] === true);
lane_assert('v3 reserves 118 while 117 is open', ($reserved['lane']['schema_id'] ?? '') === '118_photo');

$hot = bakery_agent_lanes_claim($reserved['board'], [
    'tool' => 'grok',
    'branch' => 'grok/strings',
    'mission' => 'Add keys',
    'files' => ['lang/en.php'],
], $disk);
lane_assert('v3 can claim a hot file when nobody else has it', $hot['ok'] === true);
$hotAgain = bakery_agent_lanes_claim($hot['board'], [
    'tool' => 'cursor',
    'branch' => 'cursor/strings',
    'mission' => 'Also keys',
    'files' => ['lang/en.php'],
], $disk);
lane_assert('v3 gives a hot file one writer', $hotAgain['ok'] === false);

$stage = bakery_agent_lanes_claim(bakery_agent_lanes_default_board(), [
    'tool' => 'grok',
    'branch' => 'grok/stage',
    'mission' => 'Phone check',
    'files' => ['index.php'],
    'staging' => true,
], $disk);
$stage2 = bakery_agent_lanes_claim($stage['board'], [
    'tool' => 'codex',
    'branch' => 'codex/stage',
    'mission' => 'Also phone',
    'files' => ['manager.php'],
    'staging' => true,
], $disk);
lane_assert('v3 allows one staging writer', $stage['ok'] === true && $stage2['ok'] === false);

$again = bakery_agent_lanes_claim($first['board'], [
    'tool' => 'claude',
    'branch' => 'claude/photo',
    'mission' => 'Arrival photo, narrower',
    'files' => ['complete_delivery.php'],
], $disk);
lane_assert('same tool and branch replaces its lane', $again['ok'] === true && count(bakery_agent_lanes_open($again['board'])) === 1);
lane_assert('replacement drops the old file', $again['lane']['files'] === ['complete_delivery.php']);

$bad = bakery_agent_lanes_claim(bakery_agent_lanes_default_board(), [
    'tool' => 'claude',
    'branch' => 'grok/nope',
    'mission' => 'Wrong prefix',
    'files' => ['driver.php'],
], $disk);
lane_assert('branch prefix must match the tool', $bad['ok'] === false);

$released = bakery_agent_lanes_release($first['board'], 'claude/photo');
lane_assert('release closes the lane', $released['ok'] === true && bakery_agent_lanes_open($released['board']) === []);
$after = bakery_agent_lanes_claim($released['board'], $otherFile, $disk);
lane_assert('a released schema number can be reserved again', ($after['lane']['schema_id'] ?? '') === '117_photo');

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bakery-agent-lanes-' . getmypid() . '.json';
putenv('BAKERY_AGENT_LANES=' . $tmp);
@unlink($tmp);
$script = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'agent_lane.php';
$run = static function (string $args) use ($script): array {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' ' . $args;
    $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open($cmd, $spec, $pipes, dirname(__DIR__));
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[0]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    return ['code' => $code, 'out' => $out, 'err' => $err];
};
$claimed = $run('claim --json --tool=claude --branch=claude/cli --mission=CLI --files=zones.php --schema --schema-slug=cli');
$listed = $run('list --json');
$refused = $run('claim --json --tool=codex --branch=codex/cli --mission=CLI --files=zones.php');
$freed = $run('release --json --branch=claude/cli');
@unlink($tmp);
putenv('BAKERY_AGENT_LANES');
lane_assert('cli claim writes the board', $claimed['code'] === 0 && strpos($claimed['out'], '117_cli') !== false);
lane_assert('cli list shows the open lane', $listed['code'] === 0 && strpos($listed['out'], 'claude/cli') !== false);
lane_assert('cli refuses the second writer', $refused['code'] === 1);
lane_assert('cli release succeeds', $freed['code'] === 0);
if ($claimed['code'] !== 0) {
    echo $claimed['err'] . $claimed['out'] . "\n";
}

echo $failures === 0 ? "OK\n" : "FAILURES $failures\n";
exit($failures === 0 ? 0 : 1);
