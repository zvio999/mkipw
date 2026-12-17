<?php

declare(strict_types=1);

const KIP_INDEXER_ENV = KIP_DATA_DIR . '/indexer.env';
const KIP_HISTORY_CACHE_DIR = KIP_DATA_DIR . '/history-cache';
const KIP_HISTORY_CACHE_TTL = 45;
const KIP_HISTORY_MAX_COUNT = 100;
const KIP_HISTORY_RATE_WINDOW = 600;
const KIP_HISTORY_RATE_LIMIT = 150;

/** App network key => Alchemy network subdomain. */
function kip_history_networks(): array
{
    return [
        'ethereum_mainnet' => 'eth-mainnet',
        'bsc_mainnet' => 'bnb-mainnet',
        'base_mainnet' => 'base-mainnet',
        'arbitrum_mainnet' => 'arb-mainnet',
        'optimism_mainnet' => 'opt-mainnet',
        'avalanche_mainnet' => 'avax-mainnet',
        'polygon_mainnet' => 'polygon-mainnet',
        'linea_mainnet' => 'linea-mainnet',
        'scroll_mainnet' => 'scroll-mainnet',
        'zksync_mainnet' => 'zksync-mainnet',
        'plasma_mainnet' => 'plasma-mainnet',
    ];
}

function kip_alchemy_key(): string
{
    $fromEnv = getenv('ALCHEMY_API_KEY');
    if (is_string($fromEnv) && trim($fromEnv) !== '') {
        return trim($fromEnv);
    }
    if (!is_file(KIP_INDEXER_ENV)) {
        return '';
    }
    $lines = file(KIP_INDEXER_ENV, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    foreach ($lines as $line) {
        $line = trim($line);
        if (str_starts_with($line, 'ALCHEMY_API_KEY=')) {
            return trim(substr($line, strlen('ALCHEMY_API_KEY=')));
        }
    }
    return '';
}

function kip_alchemy_key_ok(string $key): bool
{
    return preg_match('/^[A-Za-z0-9_-]{16,64}$/', $key) === 1;
}

function kip_save_alchemy_key(string $key): void
{
    $key = trim($key);
    if ($key !== '' && !kip_alchemy_key_ok($key)) {
        throw new InvalidArgumentException('That does not look like an Alchemy API key.');
    }
    if (!is_dir(KIP_DATA_DIR)) {
        mkdir(KIP_DATA_DIR, 0750, true);
    }
    if ($key === '') {
        if (is_file(KIP_INDEXER_ENV)) {
            unlink(KIP_INDEXER_ENV);
        }
        return;
    }
    $temp = KIP_INDEXER_ENV . '.tmp';
    if (file_put_contents($temp, "ALCHEMY_API_KEY={$key}\n", LOCK_EX) === false) {
        throw new RuntimeException('Could not save the Alchemy key.');
    }
    chmod($temp, 0600);
    if (!rename($temp, KIP_INDEXER_ENV)) {
        @unlink($temp);
        throw new RuntimeException('Could not save the Alchemy key.');
    }
}

function kip_history_rate_ok(): bool
{
    $ip = kip_client_ip();
    if (!is_dir(KIP_HISTORY_CACHE_DIR)) {
        @mkdir(KIP_HISTORY_CACHE_DIR, 0750, true);
    }
    $path = KIP_HISTORY_CACHE_DIR . '/rate-' . hash('sha256', $ip) . '.json';
    $now = time();
    $state = is_file($path) ? json_decode((string) @file_get_contents($path), true) : null;
    if (!is_array($state) || ($state['start'] ?? 0) < $now - KIP_HISTORY_RATE_WINDOW) {
        $state = ['start' => $now, 'count' => 0];
    }
    $state['count'] = (int) $state['count'] + 1;
    @file_put_contents($path, json_encode($state), LOCK_EX);
    return $state['count'] <= KIP_HISTORY_RATE_LIMIT;
}

function kip_history_cache_prune(): void
{
    if (random_int(1, 50) !== 1) {
        return;
    }
    foreach (glob(KIP_HISTORY_CACHE_DIR . '/*.json') ?: [] as $file) {
        if (@filemtime($file) < time() - 3600) {
            @unlink($file);
        }
    }
}

/**
 * Runs the given Alchemy requests in parallel.
 * Returns one decoded result (or an error string) per request key.
 */
function kip_alchemy_multi(string $url, array $requests): array
{
    $multi = curl_multi_init();
    $handles = [];
    foreach ($requests as $key => $params) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'alchemy_getAssetTransfers',
                'params' => [$params],
            ], JSON_UNESCAPED_SLASHES),
            CURLOPT_TIMEOUT => 12,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        curl_multi_add_handle($multi, $ch);
        $handles[$key] = $ch;
    }
    do {
        $status = curl_multi_exec($multi, $running);
        if ($running > 0) {
            curl_multi_select($multi, 1.0);
        }
    } while ($running > 0 && $status === CURLM_OK);

    $results = [];
    foreach ($handles as $key => $ch) {
        $body = curl_multi_getcontent($ch);
        $httpStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_multi_remove_handle($multi, $ch);
        curl_close($ch);
        $decoded = is_string($body) ? json_decode($body, true) : null;
        if (!is_array($decoded)) {
            $results[$key] = 'Indexer did not respond (HTTP ' . $httpStatus . ').';
        } elseif (isset($decoded['error'])) {
            $message = $decoded['error']['message'] ?? 'Indexer error.';
            $results[$key] = is_string($message) ? $message : 'Indexer error.';
        } else {
            $results[$key] = (array) ($decoded['result']['transfers'] ?? []);
        }
    }
    curl_multi_close($multi);
    return $results;
}

function kip_alchemy_transfers(string $subdomain, string $key, string $address, bool $withInternal): array
{
    $categories = $withInternal ? ['external', 'internal', 'erc20'] : ['external', 'erc20'];
    $base = [
        'fromBlock' => '0x0',
        'toBlock' => 'latest',
        'category' => $categories,
        'withMetadata' => true,
        'excludeZeroValue' => true,
        'maxCount' => '0x' . dechex(KIP_HISTORY_MAX_COUNT),
        'order' => 'desc',
    ];
    return kip_alchemy_multi("https://{$subdomain}.g.alchemy.com/v2/{$key}", [
        'out' => $base + ['fromAddress' => $address],
        'in' => $base + ['toAddress' => $address],
    ]);
}

function kip_history_slim(array $transfer): ?array
{
    $hash = (string) ($transfer['hash'] ?? '');
    if (preg_match('/^0x[0-9a-fA-F]{64}$/', $hash) !== 1) {
        return null;
    }
    $raw = is_array($transfer['rawContract'] ?? null) ? $transfer['rawContract'] : [];
    return [
        'hash' => strtolower($hash),
        'uniqueId' => (string) ($transfer['uniqueId'] ?? ''),
        'category' => (string) ($transfer['category'] ?? ''),
        'from' => strtolower((string) ($transfer['from'] ?? '')),
        'to' => strtolower((string) ($transfer['to'] ?? '')),
        'rawValue' => (string) ($raw['value'] ?? ''),
        'contract' => isset($raw['address']) ? strtolower((string) $raw['address']) : null,
        'blockTimestamp' => (string) ($transfer['metadata']['blockTimestamp'] ?? ''),
    ];
}

function kip_wallet_history(string $network, string $address): array
{
    $networks = kip_history_networks();
    if (!isset($networks[$network])) {
        throw new InvalidArgumentException('Unsupported network.');
    }
    if (preg_match('/^0x[0-9a-fA-F]{40}$/', $address) !== 1) {
        throw new InvalidArgumentException('address is not valid.');
    }
    $key = kip_alchemy_key();
    if ($key === '') {
        return ['ok' => false, 'configured' => false, 'error' => 'History indexer is not configured.'];
    }
    $address = strtolower($address);

    $cachePath = KIP_HISTORY_CACHE_DIR . '/' . hash('sha256', $network . '|' . $address) . '.json';
    if (is_file($cachePath) && @filemtime($cachePath) >= time() - KIP_HISTORY_CACHE_TTL) {
        $cached = json_decode((string) @file_get_contents($cachePath), true);
        if (is_array($cached)) {
            return $cached;
        }
    }
    if (!kip_history_rate_ok()) {
        return ['ok' => false, 'configured' => true, 'error' => 'Too many history requests. Try again shortly.'];
    }

    $subdomain = $networks[$network];
    $results = kip_alchemy_transfers($subdomain, $key, $address, true);
    // Internal transfers are only indexed on some chains; retry without them there.
    $rejected = static fn ($r) => is_string($r) && stripos($r, 'internal') !== false;
    if ($rejected($results['out']) || $rejected($results['in'])) {
        $results = kip_alchemy_transfers($subdomain, $key, $address, false);
    }
    if (is_string($results['out']) && is_string($results['in'])) {
        return ['ok' => false, 'configured' => true, 'error' => $results['out']];
    }

    $transfers = [];
    $seen = [];
    foreach (['out', 'in'] as $side) {
        if (!is_array($results[$side])) {
            continue;
        }
        foreach ($results[$side] as $transfer) {
            $slim = is_array($transfer) ? kip_history_slim($transfer) : null;
            if ($slim === null) {
                continue;
            }
            $id = $slim['uniqueId'] !== '' ? $slim['uniqueId'] : $slim['hash'] . $side;
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $transfers[] = $slim;
        }
    }
    $response = [
        'ok' => true,
        'configured' => true,
        'complete' => is_array($results['out']) && is_array($results['in']),
        'transfers' => $transfers,
    ];
    if (!is_dir(KIP_HISTORY_CACHE_DIR)) {
        @mkdir(KIP_HISTORY_CACHE_DIR, 0750, true);
    }
    if ($response['complete']) {
        @file_put_contents($cachePath, json_encode($response, JSON_UNESCAPED_SLASHES), LOCK_EX);
    }
    kip_history_cache_prune();
    return $response;
}
