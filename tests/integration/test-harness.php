<?php
require __DIR__ . '/bootstrap.php';

function bl_harness_run(string $fixture): array
{
    $command = [
        dirname(__DIR__) . '/bench/vendor/bin/wp',
        '--path=' . ABSPATH,
        'eval-file',
        __DIR__ . '/fixtures/' . $fixture,
    ];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return ['code' => proc_close($process), 'output' => $output];
}

$run = bl_harness_run('harness-pass.php');
bl_assert_same(0, $run['code'], 'a passing test exits 0');
bl_assert(str_contains($run['output'], 'ok 1 assertions'), 'a passing test reports its assertions');

$run = bl_harness_run('harness-fail.php');
bl_assert_same(1, $run['code'], 'a failed assertion exits 1');
bl_assert(str_contains($run['output'], 'recorded failure'), 'a failed assertion is reported');

$early_exits = [
    'harness-redirect-exit.php' => 'recorded before redirect',
    'harness-ajax-json.php' => 'recorded before wp_send_json_success',
    'harness-no-done.php' => null,
];
foreach ($early_exits as $fixture => $failure) {
    $run = bl_harness_run($fixture);
    bl_assert_same(1, $run['code'], "$fixture exits 1");
    bl_assert(
        str_contains($run['output'], 'FAIL test ended before bl_done()'),
        "$fixture says it ended before bl_done()\n    output: " . trim($run['output'])
    );
    if ($failure !== null) {
        bl_assert(str_contains($run['output'], $failure), "$fixture still reports its recorded failure");
    }
}

bl_done();
