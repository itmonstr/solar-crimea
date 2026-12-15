<?php
declare(strict_types=1);

function leadClientIp(array $server, array $trustedProxies): string
{
    $normalize = static function (string $address): ?string {
        $packed = @inet_pton(trim($address));
        if ($packed === false) {
            return null;
        }
        if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            $packed = substr($packed, 12);
        }
        return inet_ntop($packed);
    };
    $peer = $normalize($server['REMOTE_ADDR'] ?? '');
    if ($peer === null) {
        throw new RuntimeException('Client address unavailable');
    }
    $trusted = array_map($normalize, $trustedProxies);
    if (!in_array($peer, $trusted, true) || empty($server['HTTP_X_FORWARDED_FOR'])) {
        return $peer;
    }
    foreach (array_reverse(explode(',', $server['HTTP_X_FORWARDED_FOR'])) as $address) {
        $ip = $normalize($address);
        if ($ip === null) {
            return $peer;
        }
        if (!in_array($ip, $trusted, true)) {
            return $ip;
        }
    }
    return $peer;
}

function trackLeadRate(string $directory, array $settings, array $server, string $form, ?float $clock = null): array
{
    $mode = $settings['mode'];
    $secret = $settings['secret'];
    if (!in_array($mode, ['monitor', 'enforce'], true) || strlen($secret) < 32) {
        throw new RuntimeException('Invalid rate limit configuration');
    }
    $windows = $settings['windows'];
    if ($windows === [] || min(array_keys($windows)) < 1 || min($windows) < 1 || $settings['ban_seconds'] < 1) {
        throw new RuntimeException('Invalid rate limit thresholds');
    }
    $ip = leadClientIp($server, $settings['trusted_proxies'] ?? []);
    $key = hash_hmac('sha256', $ip, $secret);
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Rate limit directory unavailable');
    }
    $lock = @fopen($directory . '/lock-' . substr($key, 0, 2), 'c');
    if ($lock === false) {
        throw new RuntimeException('Rate limit lock unavailable');
    }
    try {
        if (!flock($lock, LOCK_EX)) {
            throw new RuntimeException('Could not lock rate limit state');
        }
        $now = $clock ?? microtime(true);
        $path = $directory . '/' . $key . '.json';
        $state = ['accepted' => [], 'blocked_until' => 0, 'thresholds' => []];
        if (is_file($path)) {
            $saved = file_get_contents($path);
            $state = json_decode($saved === false ? '' : $saved, true);
            if (!is_array($state)) {
                throw new RuntimeException('Invalid rate limit state');
            }
        }
        $longestWindow = max(array_keys($windows));
        $accepted = array_values(array_filter(
            $state['accepted'],
            static function ($at) use ($now, $longestWindow) {
                return $at > $now - $longestWindow;
            }
        ));
        $activeBlock = $mode === 'enforce' && $state['blocked_until'] > $now;
        $thresholds = $activeBlock ? $state['thresholds'] : [];
        if (!$activeBlock) {
            foreach ($windows as $seconds => $limit) {
                $count = count(array_filter($accepted, static function ($at) use ($now, $seconds) {
                    return $at > $now - $seconds;
                }));
                if ($count >= $limit) {
                    $thresholds[] = ['window_seconds' => $seconds, 'accepted_limit' => $limit];
                }
            }
        }
        $blocked = $mode === 'enforce' && ($activeBlock || $thresholds !== []);
        $blockedUntil = $activeBlock ? $state['blocked_until'] : ($blocked ? $now + $settings['ban_seconds'] : null);
        $event = [
            'time_utc' => gmdate(DATE_ATOM, (int) $now),
            'form' => $form,
            'ip_hmac' => $key,
            'mode' => $mode,
            'result' => $blocked ? ($activeBlock ? 'blocked' : 'block_started') : ($thresholds === [] ? 'accepted' : 'would_block'),
            'thresholds' => $thresholds,
            'blocked_until_utc' => $blockedUntil === null ? null : gmdate(DATE_ATOM, (int) ceil($blockedUntil)),
            'would_block_until_utc' => $mode === 'monitor' && $thresholds !== []
                ? gmdate(DATE_ATOM, (int) ceil($now + $settings['ban_seconds'])) : null,
        ];
        if (!$activeBlock) {
            if (!$blocked) {
                $accepted[] = $now;
            }
            $state = [
                'accepted' => array_slice($accepted, -max($windows)),
                'blocked_until' => $blockedUntil ?? 0,
                'thresholds' => $blocked ? $thresholds : [],
            ];
            $temporary = $path . '.new';
            $encoded = json_encode($state);
            if ($encoded === false || file_put_contents($temporary, $encoded) !== strlen($encoded) || !rename($temporary, $path)) {
                throw new RuntimeException('Could not save rate limit state');
            }
        }
        $encodedEvent = json_encode($event);
        if ($encodedEvent === false) {
            throw new RuntimeException('Could not encode rate limit event');
        }
        $line = $encodedEvent . "\n";
        $journal = $directory . '/events-' . gmdate('Y-m-d', (int) $now) . '.ndjson';
        if (file_put_contents($journal, $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
            throw new RuntimeException('Could not write rate limit journal');
        }
        return ['blocked' => $blocked, 'retry_after' => $blocked ? max(1, (int) ceil($blockedUntil - $now)) : 0];
    } finally {
        fclose($lock);
    }
}
