<?php

declare(strict_types=1);

const KIP_INDEXER_ENV = KIP_DATA_DIR . '/indexer.env';
const KIP_HISTORY_CACHE_DIR = KIP_DATA_DIR . '/history-cache';
const KIP_HISTORY_CACHE_TTL = 45;
const KIP_HISTORY_MAX_COUNT = 100;
const KIP_HISTORY_RATE_WINDOW = 600;
const KIP_HISTORY_RATE_LIMIT = 150;
const KIP_ETHERSCAN_ENV = KIP_DATA_DIR . '/etherscan.env';
const KIP_TRANSFER_TOPIC = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';
/** Block ranges per eth_getLogs call and how many run in parallel (about one day on Plasma). */
const KIP_HISTORY_SCAN_SPAN = 10000;
const KIP_HISTORY_SCAN_CHUNKS = 9;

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
    ];
}

/** Networks Alchemy cannot index: Etherscan V2 when keyed, otherwise a recent-block log scan. */
function kip_history_explorer_networks(): array
{
    return [
        'plasma_mainnet' => 9745,
    ];
}

function kip_etherscan_key(): string
{
    $fromEnv = getenv('ETHERSCAN_API_KEY');
    if (is_string($fromEnv) && trim($fromEnv) !== '') {
        return trim($fromEnv);
    }
    if (!is_file(KIP_ETHERSCAN_ENV)) {
        return '';
    }
    $lines = file(KIP_ETHERSCAN_ENV, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    foreach ($lines as $line) {
        $line = trim($line);
        if (str_starts_with($line, 'ETHERSCAN_API_KEY=')) {
            return trim(substr($line, strlen('ETHERSCAN_API_KEY=')));
        }
    }
    return '';
}

function kip_etherscan_key_ok(string $key): bool
{
    return preg_match('/^[A-Za-z0-9]{20,64}$/', $key) === 1;
}

function kip_save_etherscan_key(string $key): void
{
    $key = trim($key);
    if ($key !== '' && !kip_etherscan_key_ok($key)) {
        throw new InvalidArgumentException('That does not look like an Etherscan API key.');
    }
    if (!is_dir(KIP_DATA_DIR)) {
        mkdir(KIP_DATA_DIR, 0750, true);
    }
    if ($key === '') {
        if (is_file(KIP_ETHERSCAN_ENV)) {
            unlink(KIP_ETHERSCAN_ENV);
        }
        return;
    }
    $temp = KIP_ETHERSCAN_ENV . '.tmp';
    if (file_put_contents($temp, "ETHERSCAN_API_KEY={$key}\n", LOCK_EX) === false) {
        throw new RuntimeException('Could not save the Etherscan key.');
    }
    chmod($temp, 0600);
    if (!rename($temp, KIP_ETHERSCAN_ENV)) {
        @unlink($temp);
        throw new RuntimeException('Could not save the Etherscan key.');
    }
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

/**
 * Runs parallel HTTP requests. Each request is [url, ?jsonBody]; returns decoded JSON or null per key.
 */
function kip_history_http_multi(array $requests, int $timeout = 10): array
{
    $multi = curl_multi_init();
    $handles = [];
    foreach ($requests as $key => [$url, $body]) {
        $ch = curl_init($url);
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json'],
        ];
        if ($body !== null) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_SLASHES);
        }
        curl_setopt_array($ch, $options);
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
        $raw = curl_multi_getcontent($ch);
        curl_multi_remove_handle($multi, $ch);
        curl_close($ch);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        $results[$key] = is_array($decoded) ? $decoded : null;
    }
    curl_multi_close($multi);
    return $results;
}

function kip_history_iso(int $unix): string
{
    return gmdate('Y-m-d\TH:i:s\Z', $unix);
}

/** Etherscan V2 native + token transfers, in the same slim shape as the Alchemy path. */
function kip_etherscan_transfers(int $chainId, string $key, string $address): array
{
    $base = 'https://api.etherscan.io/v2/api?' . http_build_query([
        'chainid' => $chainId,
        'module' => 'account',
        'address' => $address,
        'page' => 1,
        'offset' => KIP_HISTORY_MAX_COUNT,
        'sort' => 'desc',
        'apikey' => $key,
    ]);
    $results = kip_history_http_multi([
        'external' => [$base . '&action=txlist', null],
        'erc20' => [$base . '&action=tokentx', null],
    ], 12);
    $transfers = [];
    foreach ($results as $category => $body) {
        if (!is_array($body)) {
            throw new RuntimeException('Etherscan did not respond.');
        }
        $rows = $body['result'] ?? null;
        if (($body['status'] ?? '') !== '1') {
            $message = (string) ($body['message'] ?? '');
            if (is_array($rows) && stripos($message, 'No transactions found') !== false) {
                continue;
            }
            throw new RuntimeException('Etherscan: ' . (is_string($rows) ? $rows : ($message ?: 'request failed')));
        }
        $perHash = [];
        foreach ((array) $rows as $row) {
            if (!is_array($row) || ($row['isError'] ?? '0') !== '0') {
                continue;
            }
            $hash = strtolower((string) ($row['hash'] ?? ''));
            if (preg_match('/^0x[0-9a-f]{64}$/', $hash) !== 1) {
                continue;
            }
            $value = (string) ($row['value'] ?? '');
            if (preg_match('/^\d+$/', $value) !== 1) {
                continue;
            }
            $index = $perHash[$hash] = ($perHash[$hash] ?? -1) + 1;
            $logIndex = isset($row['logIndex']) && preg_match('/^\d+$/', (string) $row['logIndex']) === 1
                ? (string) $row['logIndex']
                : (string) $index;
            $transfers[] = [
                'hash' => $hash,
                'uniqueId' => $category === 'erc20' ? $hash . ':log:' . $logIndex : $hash . ':external',
                'category' => $category,
                'from' => strtolower((string) ($row['from'] ?? '')),
                'to' => strtolower((string) ($row['to'] ?? '')),
                'rawValue' => $value,
                'contract' => $category === 'erc20' ? strtolower((string) ($row['contractAddress'] ?? '')) : null,
                'blockTimestamp' => kip_history_iso((int) ($row['timeStamp'] ?? 0)),
            ];
        }
    }
    return $transfers;
}

/** Token transfers to or from the address in the most recent blocks, read straight from the chain. */
function kip_history_log_scan(int $chainId, string $address): array
{
    $urls = kip_rpc_urls($chainId);
    if ($urls === []) {
        throw new RuntimeException('No RPC endpoint for chain ' . $chainId . '.');
    }
    $head = (int) kip_hex_to_dec((string) kip_rpc('eth_blockNumber', [], $chainId));
    $oldest = max(0, $head - KIP_HISTORY_SCAN_SPAN * KIP_HISTORY_SCAN_CHUNKS);
    $topicAddress = '0x' . str_repeat('0', 24) . substr($address, 2);

    $requests = [];
    $id = 0;
    for ($to = $head; $to > $oldest; $to -= KIP_HISTORY_SCAN_SPAN) {
        $from = max($oldest, $to - KIP_HISTORY_SCAN_SPAN + 1);
        foreach (['out' => [KIP_TRANSFER_TOPIC, $topicAddress], 'in' => [KIP_TRANSFER_TOPIC, null, $topicAddress]] as $side => $topics) {
            $requests[$side . $to] = [$urls[$id % count($urls)], [
                'jsonrpc' => '2.0',
                'id' => ++$id,
                'method' => 'eth_getLogs',
                'params' => [[
                    'fromBlock' => '0x' . dechex($from),
                    'toBlock' => '0x' . dechex($to),
                    'topics' => $topics,
                ]],
            ]];
        }
    }
    $requests['headBlock'] = [$urls[0], ['jsonrpc' => '2.0', 'id' => ++$id, 'method' => 'eth_getBlockByNumber', 'params' => ['0x' . dechex($head), false]]];
    $requests['oldBlock'] = [$urls[0], ['jsonrpc' => '2.0', 'id' => ++$id, 'method' => 'eth_getBlockByNumber', 'params' => ['0x' . dechex($oldest), false]]];
    $results = kip_history_http_multi($requests, 15);

    $headTs = (int) kip_hex_to_dec((string) ($results['headBlock']['result']['timestamp'] ?? '0x0'));
    $oldTs = (int) kip_hex_to_dec((string) ($results['oldBlock']['result']['timestamp'] ?? '0x0'));
    $secondsPerBlock = ($headTs > $oldTs && $head > $oldest) ? ($headTs - $oldTs) / ($head - $oldest) : 1.0;
    if ($headTs <= 0) {
        $headTs = time();
    }

    $logs = [];
    $failed = 0;
    foreach ($results as $key => $body) {
        if ($key === 'headBlock' || $key === 'oldBlock') {
            continue;
        }
        if (!is_array($body) || !isset($body['result']) || !is_array($body['result'])) {
            $failed++;
            continue;
        }
        foreach ($body['result'] as $log) {
            if (is_array($log)) {
                $logs[] = $log;
            }
        }
    }
    if ($failed > 0 && $logs === []) {
        throw new RuntimeException('Chain scan failed.');
    }

    $transfers = [];
    foreach ($logs as $log) {
        $topics = (array) ($log['topics'] ?? []);
        $hash = strtolower((string) ($log['transactionHash'] ?? ''));
        if (count($topics) !== 3 || preg_match('/^0x[0-9a-f]{64}$/', $hash) !== 1) {
            continue;
        }
        $block = (int) kip_hex_to_dec((string) ($log['blockNumber'] ?? '0x0'));
        $logIndex = kip_hex_to_dec((string) ($log['logIndex'] ?? '0x0'));
        $transfers[$hash . ':log:' . $logIndex] = [
            'hash' => $hash,
            'uniqueId' => $hash . ':log:' . $logIndex,
            'category' => 'erc20',
            'from' => '0x' . substr(strtolower((string) $topics[1]), 26),
            'to' => '0x' . substr(strtolower((string) $topics[2]), 26),
            'rawValue' => kip_hex_to_dec((string) ($log['data'] ?? '0x0')),
            'contract' => strtolower((string) ($log['address'] ?? '')),
            'blockTimestamp' => kip_history_iso((int) round($headTs - ($head - $block) * $secondsPerBlock)),
            'block' => $block,
        ];
    }
    usort($transfers, static fn ($a, $b) => $b['block'] <=> $a['block']);
    return [
        'transfers' => array_map(static function ($t) {
            unset($t['block']);
            return $t;
        }, array_slice($transfers, 0, KIP_HISTORY_MAX_COUNT * 2)),
        'complete' => $failed === 0,
    ];
}

function kip_explorer_wallet_history(string $network, string $address): array
{
    $chainId = kip_history_explorer_networks()[$network];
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

    $response = null;
    $etherscanError = null;
    $key = kip_etherscan_key();
    if ($key !== '') {
        try {
            $response = [
                'ok' => true,
                'configured' => true,
                'complete' => true,
                'source' => 'etherscan',
                'transfers' => kip_etherscan_transfers($chainId, $key, $address),
            ];
        } catch (Throwable $error) {
            $etherscanError = $error->getMessage();
        }
    }
    if ($response === null) {
        try {
            $scan = kip_history_log_scan($chainId, $address);
            $response = [
                'ok' => true,
                'configured' => true,
                'complete' => $scan['complete'],
                'source' => 'chain-scan',
                'transfers' => $scan['transfers'],
            ];
            if ($etherscanError !== null) {
                $response['warning'] = $etherscanError;
            }
        } catch (Throwable $error) {
            return ['ok' => false, 'configured' => true, 'error' => $etherscanError ?? $error->getMessage()];
        }
    }

    if (!is_dir(KIP_HISTORY_CACHE_DIR)) {
        @mkdir(KIP_HISTORY_CACHE_DIR, 0750, true);
    }
    if ($response['complete']) {
        @file_put_contents($cachePath, json_encode($response, JSON_UNESCAPED_SLASHES), LOCK_EX);
    }
    kip_history_cache_prune();
    return $response;
}

function kip_wallet_history(string $network, string $address): array
{
    $networks = kip_history_networks();
    $explorerNetworks = kip_history_explorer_networks();
    if (!isset($networks[$network]) && !isset($explorerNetworks[$network])) {
        throw new InvalidArgumentException('Unsupported network.');
    }
    if (preg_match('/^0x[0-9a-fA-F]{40}$/', $address) !== 1) {
        throw new InvalidArgumentException('address is not valid.');
    }
    if (isset($explorerNetworks[$network])) {
        return kip_explorer_wallet_history($network, strtolower($address));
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
