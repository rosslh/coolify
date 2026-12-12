<?php

/**
 * Runs pull_image() from the upgrade script with a fake docker that fails the first $failures pulls
 * made with the host's stored logins, printing $error. A pull made with DOCKER_CONFIG set (no stored
 * logins) succeeds only when $anonymousSucceeds, and only if DOCKER_CONFIG is an empty directory.
 *
 * Every pull prints a numbered marker, and loggedPulls counts the markers that reached the upgrade log.
 *
 * @return array{exitCode: int, pulls: int, anonymousPulls: int, configDirsLeft: int, loggedPulls: int}
 */
function runUpgradeScriptPullImage(string $script, int $failures, string $error = 'toomanyrequests: rate limit exceeded', bool $anonymousSucceeds = false): array
{
    $dir = sys_get_temp_dir().'/upgrade-pull-'.bin2hex(random_bytes(4));
    mkdir($dir);
    $source = file_get_contents(getcwd().'/'.$script);
    preg_match('/^log\(\) \{.*?^\}\n/ms', $source, $log);
    preg_match('/^pull_image\(\) \{.*?^\}\n/ms', $source, $pullImage);
    preg_match('/^pull_image_without_login\(\) \{.*?^\}\n/ms', $source, $pullWithoutLogin);
    $withoutLogin = $pullWithoutLogin[0] ?? '';
    $anonymousResult = $anonymousSucceeds ? 0 : 1;
    $errorArg = escapeshellarg($error);

    $harness = <<<BASH
        unset DOCKER_CONFIG
        LOGFILE="{$dir}/upgrade.log"
        docker() {
            local count=\$(cat "{$dir}/pulls" 2>/dev/null || echo 0)
            echo \$((count + 1)) > "{$dir}/pulls"
            echo "fake-pull-\$((count + 1))"
            if [ -n "\${DOCKER_CONFIG:-}" ]; then
                echo "\$DOCKER_CONFIG" >> "{$dir}/config-dirs"
                [ -d "\$DOCKER_CONFIG" ] && [ -z "\$(ls -A "\$DOCKER_CONFIG")" ] || return 1
                [ {$anonymousResult} -eq 0 ] && return 0
                echo "Error response from daemon: error from registry: denied" >&2
                return 1
            fi
            local login_count=\$(cat "{$dir}/login-pulls" 2>/dev/null || echo 0)
            echo \$((login_count + 1)) > "{$dir}/login-pulls"
            if [ "\$login_count" -lt {$failures} ]; then
                echo {$errorArg} >&2
                return 1
            fi
        }
        sleep() { :; }
        {$log[0]}
        {$pullImage[0]}
        {$withoutLogin}
        pull_image ghcr.io/coollabsio/coolify-helper:1.0.14
        BASH;

    exec('bash -c '.escapeshellarg($harness).' >/dev/null 2>&1', result_code: $exitCode);
    $pulls = (int) @file_get_contents("{$dir}/pulls");
    $configDirs = file_exists("{$dir}/config-dirs")
        ? array_filter(explode("\n", file_get_contents("{$dir}/config-dirs")))
        : [];
    $configDirsLeft = count(array_filter($configDirs, 'is_dir'));
    $loggedPulls = preg_match_all('/^fake-pull-\d+$/m', (string) @file_get_contents("{$dir}/upgrade.log"));
    exec('rm -rf '.escapeshellarg($dir));

    return [
        'exitCode' => $exitCode,
        'pulls' => $pulls,
        'anonymousPulls' => count($configDirs),
        'configDirsLeft' => $configDirsLeft,
        'loggedPulls' => $loggedPulls,
    ];
}

it('retries a rate limited image pull until it succeeds', function (string $script) {
    expect(runUpgradeScriptPullImage($script, failures: 2))
        ->toBe(['exitCode' => 0, 'pulls' => 3, 'anonymousPulls' => 0, 'configDirsLeft' => 0, 'loggedPulls' => 3]);
})->with(['scripts/upgrade.sh']);

it('fails the image pull after five attempts', function (string $script) {
    expect(runUpgradeScriptPullImage($script, failures: 10))
        ->toBe(['exitCode' => 1, 'pulls' => 5, 'anonymousPulls' => 0, 'configDirsLeft' => 0, 'loggedPulls' => 5]);
})->with(['scripts/upgrade.sh']);

it('pulls without stored logins as soon as the registry refuses the host login', function (string $script) {
    expect(runUpgradeScriptPullImage($script, failures: 10, error: 'Error response from daemon: error from registry: denied', anonymousSucceeds: true))
        ->toBe(['exitCode' => 0, 'pulls' => 2, 'anonymousPulls' => 1, 'configDirsLeft' => 0, 'loggedPulls' => 2]);
})->with(['scripts/upgrade.sh']);

it('keeps retrying with the stored logins when an image cannot be pulled without them', function (string $script) {
    expect(runUpgradeScriptPullImage($script, failures: 10, error: 'Error response from daemon: unauthorized: authentication required'))
        ->toBe(['exitCode' => 1, 'pulls' => 6, 'anonymousPulls' => 1, 'configDirsLeft' => 0, 'loggedPulls' => 6]);
})->with(['scripts/upgrade.sh']);
