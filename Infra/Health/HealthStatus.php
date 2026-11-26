<?php

declare(strict_types=1);

namespace Centraliza\Connector\Infra\Health;

/**
 * Whether the module is delivering, from what it is doing now: one level and the reasons for it, worst first.
 * The rules read only the facts given, so each one can be checked on its own.
 */
class HealthStatus
{
    public const OK = 'ok';
    public const WARN = 'warn';
    public const BAD = 'bad';
    /** Nothing to deliver: no website reports to Centraliza. */
    public const OFF = 'off';

    /** A job of every minute that has not run for this long means cron is not running. */
    public const CRON_STALE_SECONDS = 600;

    /** Below this many attempts in 15 minutes, a share of failures says little. */
    private const MIN_ATTEMPTS_FOR_RATE = 5;
    private const BAD_FAILURE_SHARE = 0.5;

    private const ORDER = [self::BAD => 0, self::WARN => 1, self::OFF => 2, self::OK => 3];

    /**
     * @param array{
     *     now: int,
     *     reporting: bool,
     *     live: bool,
     *     channel_set: bool,
     *     key_checked: bool,
     *     circuit: array{status: string, open_seconds: int},
     *     queue: array{waiting: int, oldest_seconds: int|null, stalled: bool}|null,
     *     held: int,
     *     quarantined: int,
     *     blocked_seconds: int,
     *     key_refused_seconds: int,
     *     recent: array<string, array{last_at: int|null, last10: int, last15: int, last60: int}>,
     *     cron: list<array{code: string, label: string, interval: int, last_run: int|null, status: string|null}>
     * } $facts
     * @return array{level: string, reasons: list<array{level: string, code: string, text: string, link: string}>}
     */
    public function evaluate(array $facts): array
    {
        $reasons = [];
        $add = static function (string $level, string $code, string $text, string $link = '') use (&$reasons): void {
            $reasons[] = ['level' => $level, 'code' => $code, 'text' => $text, 'link' => $link];
        };
        $recent = $facts['recent'];
        $count = static fn (string $class, string $window): int => (int)($recent[$class][$window] ?? 0);

        if (!$facts['reporting']) {
            $add(self::OFF, 'not_reporting', (string)__('Centraliza is off: no website is sending its data. Turn it on in the configuration.'), 'config');
        }
        if ($facts['reporting'] && $facts['live'] && !$facts['channel_set']) {
            $add(self::BAD, 'no_channel', (string)__('The channel ID is missing, so Centraliza rejects everything. Add it in the configuration.'), 'config');
        }

        $circuit = $facts['circuit'];
        if ($circuit['status'] === 'open') {
            $add(self::BAD, 'circuit_open', (string)__(
                'Centraliza is unavailable. Sending resumes on its own when it is back (in %1).',
                $this->duration(max(1, $circuit['open_seconds']))
            ));
        } elseif ($circuit['status'] === 'half_open') {
            $add(self::WARN, 'circuit_half_open', (string)__('Checking whether Centraliza is back after a failure.'));
        }

        if ($facts['key_refused_seconds'] > 0) {
            $add(self::BAD, 'key_refused', (string)__(
                'Centraliza rejected the API key. Check it in the configuration; sending retries in %1.',
                $this->duration($facts['key_refused_seconds'])
            ), 'config');
        }
        if ($facts['blocked_seconds'] > 0) {
            $add(self::WARN, 'rate_limited', (string)__(
                'Centraliza\'s sending limit was reached. Sending resumes in %1.',
                $this->duration($facts['blocked_seconds'])
            ));
        }

        $queue = $facts['queue'];
        if ($queue !== null && $queue['stalled']) {
            $add(self::BAD, 'queue_stalled', (string)__(
                'Store updates are not reaching Centraliza (the oldest has waited %1). The sync service may be stopped — contact technical support.',
                $this->duration((int)$queue['oldest_seconds'])
            ), 'pending');
        }
        if ($queue === null && $facts['reporting'] && $count('captured', 'last10') > 0) {
            $out = $count('delivered', 'last10') + $count('simulated', 'last10') + $count('retry', 'last10')
                + $count('postponed', 'last10') + $count('quarantined', 'last10') + $count('skipped', 'last10');
            if ($out === 0) {
                $add(self::WARN, 'nothing_out', (string)__(
                    '%1 store update(s) arrived in the last 10 minutes and none were sent. The sync service may be stopped — contact technical support.',
                    $count('captured', 'last10')
                ));
            }
        }

        $stale = [];
        $notRun = null;
        foreach ($facts['cron'] as $job) {
            if ($job['interval'] > 60) {
                continue;
            }
            $age = $job['last_run'] === null ? null : $facts['now'] - $job['last_run'];
            if ($age === null || $age > self::CRON_STALE_SECONDS) {
                $stale[] = $job['label'];
                $notRun = $age === null ? $notRun : max($notRun ?? 0, $age);
            }
        }
        if ($stale !== []) {
            $add(self::BAD, 'cron_stopped', (string)($notRun === null
                ? __('The sync service is stopped (%1). Contact technical support.', implode(', ', $stale))
                : __('The sync service has been stopped for %1 (%2). Contact technical support.', $this->duration($notRun), implode(', ', $stale))));
        }

        if ($count('lost', 'last60') > 0) {
            $add(self::BAD, 'lost', (string)__(
                '%1 store update(s) could not be sent in the last hour. Contact technical support.',
                $count('lost', 'last60')
            ));
        }
        if ($count('quarantined', 'last60') > 0) {
            $add(self::BAD, 'quarantined_now', (string)__(
                '%1 update(s) were not accepted by Centraliza in the last hour.',
                $count('quarantined', 'last60')
            ), 'pending');
        }

        $attempts = $count('delivered', 'last15') + $count('simulated', 'last15')
            + $count('retry', 'last15') + $count('quarantined', 'last15');
        $failures = $count('retry', 'last15') + $count('quarantined', 'last15');
        if ($failures > 0) {
            $share = $attempts > 0 ? $failures / $attempts : 1.0;
            $add(
                $attempts >= self::MIN_ATTEMPTS_FOR_RATE && $share >= self::BAD_FAILURE_SHARE ? self::BAD : self::WARN,
                'failures',
                (string)__('%1 of %2 send(s) failed in the last 15 minutes.', $failures, $attempts),
                'deliveries'
            );
        }

        if ($count('messages_failed', 'last60') > 0) {
            $add(self::WARN, 'messages_failed', (string)__(
                '%1 WhatsApp message(s) failed in the last hour.',
                $count('messages_failed', 'last60')
            ), 'notifications');
        }
        if ($count('callbacks_failed', 'last60') > 0) {
            $add(self::WARN, 'callbacks_failed', (string)__(
                '%1 delivery update(s) from Centraliza were refused in the last hour.',
                $count('callbacks_failed', 'last60')
            ));
        }

        if ($facts['held'] > 0) {
            $add(self::WARN, 'held', (string)__('%1 update(s) waiting to be resent.', $facts['held']), 'pending');
        }
        if ($facts['quarantined'] > 0 && $count('quarantined', 'last60') === 0) {
            $add(self::WARN, 'quarantined', (string)__(
                '%1 update(s) were not accepted and need review.',
                $facts['quarantined']
            ), 'pending');
        }
        if ($facts['reporting'] && !$facts['live']) {
            $add(self::WARN, 'dry_run', (string)__('Test mode is on: nothing is sent to Centraliza.'), 'config');
        }
        if (!$facts['key_checked']) {
            $add(self::WARN, 'key_not_checked', (string)__('The API key has not been checked yet.'), 'config');
        }

        usort($reasons, static fn (array $a, array $b): int => self::ORDER[$a['level']] <=> self::ORDER[$b['level']]);
        $level = $reasons === [] ? self::OK : $reasons[0]['level'];

        return ['level' => $level, 'reasons' => $reasons];
    }

    /**
     * A duration as people say it: "40 s", "12 min", "3 h", "2 d".
     */
    public function duration(int $seconds): string
    {
        return match (true) {
            $seconds < 60 => (string)__('%1 s', $seconds),
            $seconds < 3600 => (string)__('%1 min', intdiv($seconds, 60)),
            $seconds < 172800 => (string)__('%1 h', intdiv($seconds, 3600)),
            default => (string)__('%1 d', intdiv($seconds, 86400)),
        };
    }
}
