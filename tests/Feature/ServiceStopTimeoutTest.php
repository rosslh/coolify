<?php

use App\Actions\Service\ComposeStopTimeout;
use App\Actions\Service\DeployServiceApplication;
use App\Actions\Service\StartService;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Support\RemoteProcessCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Process;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

beforeEach(function () {
    Server::flushIdentityMap();
    Bus::fake();
    Process::fake();
    InstanceSettings::forceCreate(['id' => 0]);
    config([
        'app.maintenance.store' => 'array',
        'constants.ssh.mux_enabled' => false,
    ]);
});

function stopTimeoutService(string $composeRaw, bool $connectToDockerNetwork = false): Service
{
    $team = Team::factory()->create();
    $server = Server::factory()->create([
        'team_id' => $team->id,
        'private_key_id' => PrivateKey::factory()->create(['team_id' => $team->id])->id,
    ]);
    $destination = StandaloneDocker::query()->where('server_id', $server->id)->firstOrFail();
    $project = Project::factory()->create(['team_id' => $team->id]);
    $environment = Environment::factory()->create(['project_id' => $project->id]);

    return Service::factory()->create([
        'environment_id' => $environment->id,
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'connect_to_docker_network' => $connectToDockerNetwork,
        'docker_compose_raw' => $composeRaw,
    ]);
}

/**
 * @return list<string> the `docker compose ... up` lines of the script
 */
function stopTimeoutUpLines(Activity $activity): array
{
    return array_values(array_filter(
        explode("\n", RemoteProcessCommand::read($activity)),
        fn (string $line) => str_contains($line, 'docker compose ') && str_contains($line, ' up -d'),
    ));
}

$twoParts = "services:\n  app:\n    image: busybox:latest\n  db:\n    image: busybox:latest\n    stop_grace_period: 2m\n";

it('reads Compose durations as whole seconds, rounded up', function (mixed $value, ?int $seconds) {
    expect(ComposeStopTimeout::durationSeconds($value))->toBe($seconds);
})->with([
    'seconds' => ['45s', 45],
    'minutes' => ['2m', 120],
    'combined' => ['1m30s', 90],
    'hours with a fraction' => ['1.5h', 5400],
    'milliseconds round up' => ['1500ms', 2],
    'zero' => ['0', 0],
    'hours, minutes and seconds' => ['1h2m3s', 3723],
    'a leading decimal point' => ['.5s', 1],
    'microseconds' => ['500000us', 1],
    'micro sign' => ['1500000µs', 2],
    'an interpolation' => ['${GRACE:-2m}', null],
    'no unit' => ['45', null],
    'an unknown unit' => ['2d', null],
    'negative' => ['-5s', null],
    'a plus sign' => ['+5s', null],
    'spaces around' => [' 40s ', null],
    'an integer' => [45, null],
    'empty' => ['', null],
    'an array' => [['45s'], null],
    'a boolean' => [true, null],
]);

it('gives at least 30 seconds and never less than the longest declared value', function (array $services, ?int $seconds) {
    expect(ComposeStopTimeout::seconds($services))->toBe($seconds);
})->with([
    'none declared' => [['app' => ['image' => 'a'], 'db' => ['image' => 'b']], 30],
    'a short declared value' => [['app' => ['stop_grace_period' => '5s']], 30],
    'the longest of several' => [['app' => ['stop_grace_period' => '45s'], 'db' => ['stop_grace_period' => '2m'], 'cache' => []], 120],
    'no services' => [[], 30],
    'a value it cannot read' => [['app' => ['stop_grace_period' => '45s'], 'db' => ['stop_grace_period' => '${GRACE}']], null],
    'a service that extends another' => [['base' => ['stop_grace_period' => '2m'], 'worker' => ['extends' => ['service' => 'base']]], null],
]);

it('leaves the timeout to Compose for a deploy of a part that inherits its shutdown time', function () {
    $service = stopTimeoutService("services:\n  base:\n    image: busybox:latest\n    stop_grace_period: 2m\n  worker:\n    extends:\n      service: base\n");
    $service->parse();
    $worker = $service->applications()->where('name', 'worker')->first() ?? $service->databases()->where('name', 'worker')->firstOrFail();

    $lines = stopTimeoutUpLines(DeployServiceApplication::run($worker));

    expect($lines)->toHaveCount(1)
        ->and($lines[0])->not->toContain('--timeout');
});

it('gives a pull and restart the longest declared shutdown time', function () use ($twoParts) {
    $service = stopTimeoutService($twoParts);

    $lines = stopTimeoutUpLines(StartService::run($service, pullLatestImages: true, stopBeforeStart: true));

    expect($lines)->toHaveCount(1)
        ->and($lines[0])->toContain('up -d --remove-orphans --force-recreate --build --timeout 120 < /dev/null');
});

it('gives a service that declares no shutdown time 30 seconds on start', function () {
    $service = stopTimeoutService("services:\n  app:\n    image: busybox:latest\n");

    $lines = stopTimeoutUpLines(StartService::run($service));

    expect($lines)->toHaveCount(1)
        ->and($lines[0])->toContain(' --build --timeout 30 < /dev/null');
});

it('sets the shutdown time on the create step when containers join the predefined network first', function () use ($twoParts) {
    $service = stopTimeoutService($twoParts, connectToDockerNetwork: true);

    $lines = stopTimeoutUpLines(StartService::run($service, pullLatestImages: true));

    expect($lines)->toHaveCount(1)
        ->and($lines[0])->toContain(' --force-recreate --build --timeout 120 --no-start < /dev/null');
});

it('leaves the timeout to Compose when a declared shutdown time cannot be read', function () {
    $service = stopTimeoutService("services:\n  app:\n    image: busybox:latest\n    stop_grace_period: \${APP_GRACE:-2m}\n");

    $lines = stopTimeoutUpLines(StartService::run($service, pullLatestImages: true));

    expect($lines)->toHaveCount(1)
        ->and($lines[0])->not->toContain('--timeout');
});

it('gives a deploy of one service part only its own shutdown time', function () use ($twoParts) {
    $service = stopTimeoutService($twoParts);
    $service->parse();

    $lines = stopTimeoutUpLines(DeployServiceApplication::run($service->applications()->where('name', 'app')->firstOrFail(), pullLatestImages: true));

    expect($lines)->toHaveCount(1)
        ->and($lines[0])->toContain(' up -d --no-deps --timeout 30 ');
});

it('gives a deploy of a service part with a declared shutdown time that time', function () use ($twoParts) {
    $service = stopTimeoutService($twoParts);
    $service->parse();
    $part = $service->applications()->where('name', 'db')->first() ?? $service->databases()->where('name', 'db')->firstOrFail();

    $lines = stopTimeoutUpLines(DeployServiceApplication::run($part, pullLatestImages: true, forceRebuild: true));

    expect($lines)->toHaveCount(1)
        ->and($lines[0])->toContain(' up -d --no-deps --build --timeout 120 ');
});
