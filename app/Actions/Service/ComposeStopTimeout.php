<?php

namespace App\Actions\Service;

/**
 * The shutdown time a service gets when `docker compose up` recreates its containers.
 *
 * When `up` recreates a running container (Pull latest and restart, Force Restart, the deploy API and
 * its webhook, saving a service with instant deploy, a deploy of one service part), Compose stops
 * the old container with `--timeout` if it is given. Without it, Docker
 * uses the container's own stop timeout: the `stop_grace_period` of the Compose file, or Docker's
 * default of 10 seconds when the service declares none, which kills a service that needs longer to
 * shut down cleanly. A flat `--timeout` would cut services that declare more. So the timeout is the
 * longest `stop_grace_period` of the services that `up` handles, and at least 30 seconds, the time
 * a plain Restart gives (StopService). No service gets less than it declares.
 *
 * Limits: one timeout covers every container `up` handles, so a container that ignores SIGTERM in a
 * stack that declares 2m now waits 2m rather than 10 s. Compose's stop of the services that depend on a
 * recreated one (`depends_on` with `restart: true`) passes no timeout, so those keep their own value.
 * A value this cannot read (`${VAR}`, or a service that `extends` another) leaves the flag off, so
 * every container gets its own value as before rather than a timeout that might cut one.
 * The value is read from the new compose file, so after a deploy that lowers a `stop_grace_period` the
 * old container gets the new value (at least 30 seconds), and orphans that `--remove-orphans` removes get
 * the computed timeout rather than their own.
 */
class ComposeStopTimeout
{
    public const MINIMUM_SECONDS = 30;

    /**
     * The `--timeout` option for a `docker compose up` that may recreate running containers, with a
     * leading space. It is empty when a `stop_grace_period` cannot be read (for example `${VAR}`), so
     * Compose uses each container's own value, as it did before.
     */
    public static function option(?string $dockerCompose, ?string $onlyService = null): string
    {
        $services = data_get(parseDockerComposeYaml((string) $dockerCompose), 'services');
        $services = is_array($services) ? $services : [];
        if ($onlyService !== null) {
            $services = array_intersect_key($services, [$onlyService => true]);
        }
        $seconds = self::seconds($services);

        return $seconds === null ? '' : " --timeout {$seconds}";
    }

    /**
     * @param  array<mixed>  $services  the `services` map of a Compose file
     */
    public static function seconds(array $services): ?int
    {
        $longest = self::MINIMUM_SECONDS;
        foreach ($services as $service) {
            // Coolify does not resolve `extends`, so the inherited value is unknown.
            if (data_get($service, 'extends') !== null) {
                return null;
            }
            $declared = data_get($service, 'stop_grace_period');
            if ($declared === null) {
                continue;
            }
            $seconds = self::durationSeconds($declared);
            if ($seconds === null) {
                return null;
            }
            $longest = max($longest, $seconds);
        }

        return $longest;
    }

    /**
     * Whole seconds, rounded up, of a Compose duration in Go's format ("45s", "2m", "1m30s", "1.5h").
     * Null when it is anything else, a sign included.
     */
    public static function durationSeconds(mixed $value): ?int
    {
        if (! is_string($value)) {
            return null;
        }
        if ($value === '0') {
            return 0;
        }
        $unitSeconds = ['ns' => 1e-9, 'us' => 1e-6, 'µs' => 1e-6, 'μs' => 1e-6, 'ms' => 1e-3, 's' => 1, 'm' => 60, 'h' => 3600];
        if (preg_match('/^(?:(?:\d+(?:\.\d*)?|\.\d+)(?:ns|us|µs|μs|ms|s|m|h))+$/u', $value) !== 1) {
            return null;
        }
        preg_match_all('/(\d+(?:\.\d*)?|\.\d+)(ns|us|µs|μs|ms|s|m|h)/u', $value, $parts, PREG_SET_ORDER);
        $total = 0.0;
        foreach ($parts as [, $number, $unit]) {
            $total += (float) $number * $unitSeconds[$unit];
        }

        return (int) ceil(round($total, 6));
    }
}
