<?php

declare(strict_types=1);

require_once __DIR__ . '/tokens.php';

const KIP_TOKEN_META_FILE = KIP_DATA_DIR . '/token-meta.json';

/** Service-fee chain key => history network, chain id, native coin and explorer. */
function kip_fee_history_chains(): array
{
    return [
        'bep20' => ['network' => 'bsc_mainnet', 'chainId' => 56, 'native' => 'BNB', 'explorer' => 'https://bscscan.com'],
        'ethereum' => ['network' => 'ethereum_mainnet', 'chainId' => 1, 'native' => 'ETH', 'explorer' => 'https://etherscan.io'],
        'base' => ['network' => 'base_mainnet', 'chainId' => 8453, 'native' => 'ETH', 'explorer' => 'https://basescan.org'],
        'arbitrum' => ['network' => 'arbitrum_mainnet', 'chainId' => 42161, 'native' => 'ETH', 'explorer' => 'https://arbiscan.io'],
        'optimism' => ['network' => 'optimism_mainnet', 'chainId' => 10, 'native' => 'ETH', 'explorer' => 'https://optimistic.etherscan.io'],
        'avalanche' => ['network' => 'avalanche_mainnet', 'chainId' => 43114, 'native' => 'AVAX', 'explorer' => 'https://snowtrace.io'],
        'polygon' => ['network' => 'polygon_mainnet', 'chainId' => 137, 'native' => 'POL', 'explorer' => 'https://polygonscan.com'],
        'linea' => ['network' => 'linea_mainnet', 'chainId' => 59144, 'native' => 'ETH', 'explorer' => 'https://lineascan.build'],
        'scroll' => ['network' => 'scroll_mainnet', 'chainId' => 534352, 'native' => 'ETH', 'explorer' => 'https://scrollscan.com'],
        'zksync' => ['network' => 'zksync_mainnet', 'chainId' => 324, 'native' => 'ETH', 'explorer' => 'https://era.zksync.network'],
        'plasma' => ['network' => 'plasma_mainnet', 'chainId' => 9745, 'native' => 'XPL', 'explorer' => 'https://plasmascan.to'],
    ];
}

function kip_fee_format_units(string $raw, int $decimals): string
{
    $raw = ltrim($raw, '0');
    if ($raw === '') {
        return '0';
    }
    if ($decimals <= 0) {
        return $raw;
    }
    $padded = str_pad($raw, $decimals + 1, '0', STR_PAD_LEFT);
    $whole = substr($padded, 0, -$decimals);
    $fraction = rtrim(substr($padded, -$decimals), '0');
    return $fraction === '' ? $whole : $whole . '.' . $fraction;
}

function kip_fee_abi_string(string $hex): string
{
    $hex = preg_replace('/^0x/', '', $hex) ?? '';
    if (strlen($hex) >= 128) {
        $length = (int) kip_hex_to_dec(substr($hex, 64, 64));
        $text = (string) hex2bin(substr($hex, 128, $length * 2));
    } elseif (strlen($hex) === 64) {
        $text = rtrim((string) hex2bin($hex), "\0");
    } else {
        return '';
    }
    $text = trim((string) preg_replace('/[^\x20-\x7E]/', '', $text));
    return substr($text, 0, 16);
}

/** Symbol and decimals for token contracts, read once from the chain and cached on disk. */
function kip_fee_token_meta(int $chainId, array $contracts): array
{
    $cache = is_file(KIP_TOKEN_META_FILE) ? json_decode((string) @file_get_contents(KIP_TOKEN_META_FILE), true) : [];
    $cache = is_array($cache) ? $cache : [];
    $missing = [];
    foreach (array_unique($contracts) as $contract) {
        if (!isset($cache[$chainId . ':' . $contract])) {
            $missing[] = $contract;
        }
    }
    $urls = kip_rpc_urls($chainId);
    if ($missing !== [] && $urls !== []) {
        $requests = [];
        $id = 0;
        foreach (array_slice($missing, 0, 60) as $contract) {
            foreach (['symbol' => '0x95d89b41', 'decimals' => '0x313ce567'] as $field => $selector) {
                $requests[$contract . '|' . $field] = [$urls[$id % count($urls)], [
                    'jsonrpc' => '2.0',
                    'id' => ++$id,
                    'method' => 'eth_call',
                    'params' => [['to' => $contract, 'data' => $selector], 'latest'],
                ]];
            }
        }
        $results = kip_history_http_multi($requests, 10);
        foreach (array_slice($missing, 0, 60) as $contract) {
            $symbolHex = $results[$contract . '|symbol']['result'] ?? null;
            $decimalsHex = $results[$contract . '|decimals']['result'] ?? null;
            // Public RPCs rate-limit bursts; retry one by one before giving up.
            try {
                if (!is_string($symbolHex)) {
                    $symbolHex = kip_rpc('eth_call', [['to' => $contract, 'data' => '0x95d89b41'], 'latest'], $chainId);
                }
                if (!is_string($decimalsHex)) {
                    $decimalsHex = kip_rpc('eth_call', [['to' => $contract, 'data' => '0x313ce567'], 'latest'], $chainId);
                }
            } catch (Throwable $error) {
                continue;
            }
            if (!is_string($symbolHex) || !is_string($decimalsHex)) {
                continue;
            }
            $decimals = $decimalsHex === '0x' ? 18 : (int) kip_hex_to_dec($decimalsHex);
            $cache[$chainId . ':' . $contract] = [
                'symbol' => kip_fee_abi_string($symbolHex) ?: 'TOKEN',
                'decimals' => max(0, min(36, $decimals)),
            ];
        }
        if (!is_dir(KIP_DATA_DIR)) {
            @mkdir(KIP_DATA_DIR, 0750, true);
        }
        @file_put_contents(KIP_TOKEN_META_FILE, json_encode($cache, JSON_UNESCAPED_SLASHES), LOCK_EX);
    }
    $out = [];
    foreach ($contracts as $contract) {
        $out[$contract] = $cache[$chainId . ':' . $contract] ?? ['symbol' => 'TOKEN', 'decimals' => 18];
    }
    return $out;
}

/**
 * Contract => symbol/decimals for tokens we trust on this chain: the admin token lists
 * plus the CoinGecko-verified catalog. Look-alike scam tokens fall outside this set.
 */
function kip_fee_verified_tokens(string $chainKey, array $config): array
{
    $verified = [];
    try {
        foreach ((array) (kip_token_catalog($chainKey)['tokens'] ?? []) as $row) {
            if (is_array($row) && isset($row[0], $row[1], $row[3])) {
                $verified[strtolower((string) $row[0])] = ['symbol' => (string) $row[1], 'decimals' => (int) $row[3]];
            }
        }
    } catch (Throwable $error) {
        // Catalog unavailable: admin-listed tokens still count as verified.
    }
    $chainTokens = (array) ($config['chainTokens'] ?? []);
    $adminTokens = array_map(static fn ($t) => (array) $t, (array) ($chainTokens[$chainKey] ?? []));
    if ($chainKey === 'bep20') {
        $adminTokens = array_merge($adminTokens, (array) ($config['defaultTokens'] ?? []));
    }
    foreach ($adminTokens as $token) {
        $contract = strtolower(trim((string) ($token['contractAddress'] ?? '')));
        if (preg_match('/^0x[0-9a-f]{40}$/', $contract) === 1) {
            $verified[$contract] = [
                'symbol' => (string) ($token['symbol'] ?? 'TOKEN'),
                'decimals' => (int) ($token['decimals'] ?? 18),
            ];
        }
    }
    return $verified;
}

/** Incoming transfers to a chain's fee collector, newest first. */
function kip_fee_history(string $chainKey): array
{
    $chains = kip_fee_history_chains();
    $managed = kip_managed_chains();
    if (!isset($managed[$chainKey])) {
        throw new InvalidArgumentException('Unknown chain.');
    }
    $config = kip_load_config();
    $fee = $config['serviceFees'][$chainKey] ?? kip_default_service_fee();
    $collector = trim((string) ($fee['feeCollectorAddress'] ?? ''));
    $base = ['ok' => true, 'chain' => $chainKey, 'chainName' => $managed[$chainKey], 'collector' => $collector, 'rows' => []];
    if ($collector === '') {
        return $base + ['note' => 'No collector address set.'];
    }
    if (!isset($chains[$chainKey])) {
        return $base + ['note' => 'Fee history for this network is not indexed yet.'];
    }
    $spec = $chains[$chainKey];
    $history = kip_wallet_history($spec['network'], $collector);
    if (empty($history['ok'])) {
        return ['ok' => false, 'chain' => $chainKey, 'chainName' => $managed[$chainKey], 'collector' => $collector, 'error' => (string) ($history['error'] ?? 'History unavailable.')];
    }

    $collectorLc = strtolower($collector);
    $incoming = array_values(array_filter(
        (array) ($history['transfers'] ?? []),
        static fn ($t) => is_array($t) && strtolower((string) ($t['to'] ?? '')) === $collectorLc
    ));
    $contracts = [];
    foreach ($incoming as $t) {
        if (!empty($t['contract'])) {
            $contracts[] = strtolower((string) $t['contract']);
        }
    }
    $contracts = array_values(array_unique($contracts));
    $verified = kip_fee_verified_tokens($chainKey, $config);
    $unknown = array_values(array_filter($contracts, static fn ($c) => !isset($verified[$c])));
    $meta = $unknown === [] ? [] : kip_fee_token_meta($spec['chainId'], $unknown);

    $rows = [];
    foreach ($incoming as $t) {
        $raw = (string) ($t['rawValue'] ?? '0');
        $raw = str_starts_with($raw, '0x') ? kip_hex_to_dec($raw) : (preg_match('/^\d+$/', $raw) === 1 ? $raw : '0');
        $contract = !empty($t['contract']) ? strtolower((string) $t['contract']) : null;
        if ($contract === null) {
            $tokenMeta = ['symbol' => $spec['native'], 'decimals' => 18];
        } else {
            $tokenMeta = $verified[$contract] ?? $meta[$contract] ?? ['symbol' => 'TOKEN', 'decimals' => 18];
        }
        $hash = (string) ($t['hash'] ?? '');
        $rows[] = [
            'hash' => $hash,
            'time' => (string) ($t['blockTimestamp'] ?? ''),
            'from' => strtolower((string) ($t['from'] ?? '')),
            'token' => $tokenMeta['symbol'],
            'verified' => $contract === null || isset($verified[$contract]),
            'contract' => $contract,
            'amount' => kip_fee_format_units($raw, (int) $tokenMeta['decimals']),
            'url' => $spec['explorer'] . '/tx/' . $hash,
            'payerUrl' => $spec['explorer'] . '/address/' . strtolower((string) ($t['from'] ?? '')),
        ];
    }
    usort($rows, static fn ($a, $b) => strcmp($b['time'], $a['time']));
    $base['rows'] = $rows;
    $base['source'] = (string) ($history['source'] ?? 'alchemy');
    $base['complete'] = !empty($history['complete']);
    return $base;
}
