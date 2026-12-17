<?php

declare(strict_types=1);

const KIP_TOKEN_CACHE_DIR = KIP_DATA_DIR . '/token-cache';
const KIP_TOKEN_CACHE_TTL = 86400;
const KIP_TOKEN_CATALOG_MAX = 6000;
const KIP_SPL_TOKEN_PROGRAM = 'TokenkegQfeZyiNwAJbNbGKPFXCWuBvf9Ss623VQ5DA';
const KIP_DOT_ASSET_METADATA_PREFIX = '0x682a59d51ab9e48a8c8cc418ff9708d2b5f3822e35ca2f31ce3526eab1363fd2';

/** App chain key => CoinGecko token-list platform. */
function kip_token_evm_platforms(): array
{
    return [
        'bep20' => 'binance-smart-chain',
        'ethereum' => 'ethereum',
        'base' => 'base',
        'arbitrum' => 'arbitrum-one',
        'optimism' => 'optimistic-ethereum',
        'avalanche' => 'avalanche',
        'polygon' => 'polygon-pos',
        'linea' => 'linea',
        'scroll' => 'scroll',
        'zksync' => 'zksync',
        'plasma' => 'plasma',
    ];
}

function kip_token_chains(): array
{
    return array_merge(array_keys(kip_token_evm_platforms()), ['tron', 'sol', 'dot', 'near', 'ton', 'apt', 'sui']);
}

function kip_token_http(string $url, ?array $postJson = null, int $timeout = 25): array
{
    $ch = curl_init($url);
    $headers = ['Accept: application/json', 'User-Agent: KipWallet/1.0'];
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_ENCODING => '',
    ];
    if ($postJson !== null) {
        $headers[] = 'Content-Type: application/json';
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = json_encode($postJson, JSON_UNESCAPED_SLASHES);
    }
    $options[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $options);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if (!is_string($body) || $status < 200 || $status >= 300) {
        throw new RuntimeException("Token source failed ({$status}): {$url}");
    }
    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        throw new RuntimeException("Token source returned invalid JSON: {$url}");
    }
    return $decoded;
}

/** One catalog row: [address, symbol, name, decimals, logoUrl, verified]. */
function kip_token_row(string $address, $symbol, $name, $decimals, $logo, bool $verified): ?array
{
    $symbol = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', (string) $symbol) ?? '');
    $name = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', (string) $name) ?? '');
    $decimals = (int) $decimals;
    if ($address === '' || $symbol === '' || mb_strlen($symbol) > 24 || $decimals < 0 || $decimals > 36) {
        return null;
    }
    $logo = is_string($logo) && preg_match('#^https://#i', $logo) === 1 ? $logo : '';
    return [$address, $symbol, $name === '' ? $symbol : mb_substr($name, 0, 64), $decimals, $logo, $verified ? 1 : 0];
}

function kip_token_build_evm(string $platform): array
{
    $list = kip_token_http("https://tokens.coingecko.com/{$platform}/all.json");
    $rows = [];
    foreach ((array) ($list['tokens'] ?? []) as $t) {
        $address = strtolower((string) ($t['address'] ?? ''));
        if (preg_match('/^0x[0-9a-f]{40}$/', $address) !== 1 || $address === '0x0000000000000000000000000000000000000000') {
            continue;
        }
        $row = kip_token_row($address, $t['symbol'] ?? '', $t['name'] ?? '', $t['decimals'] ?? 18, $t['logoURI'] ?? '', true);
        if ($row !== null) {
            $rows[] = $row;
        }
    }
    return $rows;
}

function kip_token_build_sol(): array
{
    $list = kip_token_http('https://lite-api.jup.ag/tokens/v2/tag?query=verified', null, 40);
    usort($list, static fn ($a, $b) => ((float) ($b['mcap'] ?? 0)) <=> ((float) ($a['mcap'] ?? 0)));
    $rows = [];
    foreach ($list as $t) {
        $mint = (string) ($t['id'] ?? '');
        if (($t['tokenProgram'] ?? KIP_SPL_TOKEN_PROGRAM) !== KIP_SPL_TOKEN_PROGRAM) {
            continue;
        }
        if (preg_match('/^[1-9A-HJ-NP-Za-km-z]{32,44}$/', $mint) !== 1 || $mint === 'So11111111111111111111111111111111111111112') {
            continue;
        }
        $row = kip_token_row($mint, $t['symbol'] ?? '', $t['name'] ?? '', $t['decimals'] ?? 0, $t['icon'] ?? '', !empty($t['isVerified']));
        if ($row !== null) {
            $rows[] = $row;
        }
    }
    return $rows;
}

function kip_token_build_tron(): array
{
    $rows = [];
    $seen = [];
    for ($start = 0; $start < 1500; $start += 500) {
        $page = kip_token_http("https://apilist.tronscanapi.com/api/tokens/overview?start={$start}&limit=500&filter=trc20&sort=volume24hInTrx&order=desc&verifier=all");
        foreach ((array) ($page['tokens'] ?? []) as $t) {
            $address = (string) ($t['contractAddress'] ?? '');
            if (preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/', $address) !== 1 || isset($seen[$address])) {
                continue;
            }
            if (!empty($t['redTag']) || !empty($t['greyTag']) || (int) ($t['canShow'] ?? 1) !== 1) {
                continue;
            }
            $seen[$address] = true;
            $row = kip_token_row($address, $t['abbr'] ?? '', $t['name'] ?? '', $t['decimal'] ?? 0, $t['imgUrl'] ?? '', !empty($t['vip']));
            if ($row !== null) {
                $rows[] = $row;
            }
        }
        if (count((array) ($page['tokens'] ?? [])) < 500) {
            break;
        }
    }
    return $rows;
}

function kip_token_build_ton(): array
{
    $list = kip_token_http('https://api.ston.fi/v1/assets/query', [
        'condition' => '!asset:blacklisted & !asset:deprecated & (asset:default_symbol | asset:popular | asset:liquidity:high | asset:liquidity:medium | asset:liquidity:low)',
    ], 40);
    $assets = (array) ($list['asset_list'] ?? []);
    usort($assets, static fn ($a, $b) => ((float) ($b['popularity_index'] ?? 0)) <=> ((float) ($a['popularity_index'] ?? 0)));
    $rows = [];
    foreach ($assets as $a) {
        if (($a['kind'] ?? '') !== 'Jetton') {
            continue;
        }
        $address = (string) ($a['contract_address'] ?? '');
        if (preg_match('/^[EU]Q[A-Za-z0-9_-]{46}$/', $address) !== 1) {
            continue;
        }
        $meta = is_array($a['meta'] ?? null) ? $a['meta'] : $a;
        $tags = (array) ($a['tags'] ?? []);
        $verified = in_array('asset:default_symbol', $tags, true) && !in_array('asset:community', $tags, true);
        $row = kip_token_row($address, $meta['symbol'] ?? '', $meta['display_name'] ?? '', $meta['decimals'] ?? 9, $meta['image_url'] ?? '', $verified);
        if ($row !== null) {
            $rows[] = $row;
        }
    }
    return $rows;
}

function kip_token_build_near(): array
{
    $metadata = kip_token_http('https://api.ref.finance/list-token', null, 40);
    $prices = [];
    try {
        $prices = kip_token_http('https://api.ref.finance/list-token-price', null, 40);
    } catch (Throwable $error) {
        // Without prices only whitelisted tokens are listed.
    }
    $whitelist = [];
    $rpc = kip_token_http('https://rpc.mainnet.near.org', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'query',
        'params' => [
            'request_type' => 'call_function',
            'finality' => 'final',
            'account_id' => 'v2.ref-finance.near',
            'method_name' => 'get_whitelisted_tokens',
            'args_base64' => base64_encode('{}'),
        ],
    ]);
    $raw = $rpc['result']['result'] ?? null;
    if (is_array($raw)) {
        $decoded = json_decode(implode('', array_map('chr', $raw)), true);
        if (is_array($decoded)) {
            $whitelist = array_flip($decoded);
        }
    }
    $verifiedRows = [];
    $otherRows = [];
    foreach ($metadata as $contract => $t) {
        $contract = strtolower((string) $contract);
        if (!is_array($t) || preg_match('/^[a-z0-9._-]{2,64}$/', $contract) !== 1 || $contract === 'wrap.near') {
            continue;
        }
        $verified = isset($whitelist[$contract]);
        $price = (float) ($prices[$contract]['price'] ?? 0);
        if (!$verified && $price <= 0) {
            continue;
        }
        $icon = (string) ($t['icon'] ?? '');
        $row = kip_token_row($contract, $t['symbol'] ?? '', $t['name'] ?? '', $t['decimals'] ?? 0, str_starts_with($icon, 'https://') ? $icon : '', $verified);
        if ($row === null) {
            continue;
        }
        if ($verified) {
            $verifiedRows[] = $row;
        } else {
            $otherRows[] = $row;
        }
    }
    return array_merge($verifiedRows, $otherRows);
}

function kip_token_build_apt(): array
{
    $list = kip_token_http('https://raw.githubusercontent.com/PanoraExchange/Aptos-Tokens/main/token-list.json');
    $rows = [];
    foreach ($list as $t) {
        if (!empty($t['isBanned'])) {
            continue;
        }
        $address = (string) ($t['tokenAddress'] ?? '');
        if ($address === '') {
            $address = (string) ($t['faAddress'] ?? '');
        }
        if ($address === '' || $address === '0x1::aptos_coin::AptosCoin' || $address === '0xa') {
            continue;
        }
        $tags = (array) ($t['panoraTags'] ?? []);
        $row = kip_token_row($address, $t['symbol'] ?? '', $t['name'] ?? '', $t['decimals'] ?? 8, $t['logoUrl'] ?? '', in_array('Verified', $tags, true));
        if ($row !== null) {
            $rows[] = $row;
        }
    }
    return $rows;
}

/** Sui coin types (0x<64 hex>::module::NAME); generics and native SUI are skipped. */
function kip_token_build_sui(): array
{
    $list = kip_token_http('https://tokens.coingecko.com/sui/all.json');
    $rows = [];
    foreach ((array) ($list['tokens'] ?? []) as $t) {
        $raw = trim((string) ($t['address'] ?? ''));
        if (preg_match('/^0x([0-9a-fA-F]{1,64})::([A-Za-z_][A-Za-z0-9_]*)::([A-Za-z_][A-Za-z0-9_]*)$/', $raw, $m) !== 1) {
            continue;
        }
        $address = '0x' . str_pad(strtolower($m[1]), 64, '0', STR_PAD_LEFT) . '::' . $m[2] . '::' . $m[3];
        if ($address === '0x' . str_repeat('0', 63) . '2::sui::SUI') {
            continue;
        }
        $row = kip_token_row($address, $t['symbol'] ?? '', $t['name'] ?? '', $t['decimals'] ?? 9, $t['logoURI'] ?? '', true);
        if ($row !== null) {
            $rows[] = $row;
        }
    }
    return $rows;
}

function kip_catalog_scale_compact(string $bytes, int &$offset): int
{
    $first = ord($bytes[$offset]);
    $mode = $first & 3;
    if ($mode === 0) {
        $offset += 1;
        return $first >> 2;
    }
    if ($mode === 1) {
        $value = unpack('v', substr($bytes, $offset, 2))[1];
        $offset += 2;
        return $value >> 2;
    }
    $value = unpack('V', substr($bytes, $offset, 4))[1];
    $offset += 4;
    return $value >> 2;
}

function kip_catalog_dot_rpc(string $method, array $params)
{
    $response = kip_token_http('https://polkadot-asset-hub-rpc.polkadot.io', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => $method,
        'params' => $params,
    ]);
    if (isset($response['error'])) {
        throw new RuntimeException('Asset Hub RPC error.');
    }
    return $response['result'] ?? null;
}

function kip_token_build_dot(): array
{
    $keys = [];
    $start = null;
    do {
        $page = (array) kip_catalog_dot_rpc('state_getKeysPaged', [KIP_DOT_ASSET_METADATA_PREFIX, 1000, $start]);
        $keys = array_merge($keys, $page);
        $start = $page === [] ? null : end($page);
    } while (count($page) === 1000);

    $verifiedIds = ['1984' => true, '1337' => true, '30' => true, '23' => true];
    $rows = [];
    foreach (array_chunk($keys, 200) as $chunk) {
        $result = (array) kip_catalog_dot_rpc('state_queryStorageAt', [$chunk]);
        foreach ((array) ($result[0]['changes'] ?? []) as [$key, $value]) {
            if (!is_string($value) || strlen($value) < 40) {
                continue;
            }
            $assetId = (string) unpack('V', (string) hex2bin(substr($key, -8)))[1];
            $bytes = (string) hex2bin(substr($value, 2));
            $offset = 16;
            $nameLen = kip_catalog_scale_compact($bytes, $offset);
            $name = substr($bytes, $offset, $nameLen);
            $offset += $nameLen;
            $symbolLen = kip_catalog_scale_compact($bytes, $offset);
            $symbol = substr($bytes, $offset, $symbolLen);
            $offset += $symbolLen;
            $decimals = ord($bytes[$offset] ?? "\0");
            $frozen = ord($bytes[$offset + 1] ?? "\0") === 1;
            if ($frozen || !mb_check_encoding($symbol, 'UTF-8') || !mb_check_encoding($name, 'UTF-8')) {
                continue;
            }
            $row = kip_token_row($assetId, $symbol, $name, $decimals, '', isset($verifiedIds[$assetId]));
            if ($row !== null) {
                $rows[] = $row;
            }
        }
    }
    usort($rows, static fn ($a, $b) => [$b[5], (int) $a[0]] <=> [$a[5], (int) $b[0]]);
    return $rows;
}

function kip_token_build(string $chain): array
{
    $platforms = kip_token_evm_platforms();
    if (isset($platforms[$chain])) {
        return kip_token_build_evm($platforms[$chain]);
    }
    switch ($chain) {
        case 'sol':
            return kip_token_build_sol();
        case 'tron':
            return kip_token_build_tron();
        case 'ton':
            return kip_token_build_ton();
        case 'near':
            return kip_token_build_near();
        case 'apt':
            return kip_token_build_apt();
        case 'dot':
            return kip_token_build_dot();
        case 'sui':
            return kip_token_build_sui();
    }
    throw new InvalidArgumentException('Unknown chain.');
}

/** Cached for a day; a stale copy is served when every source is down. */
function kip_token_catalog(string $chain): array
{
    if (!in_array($chain, kip_token_chains(), true)) {
        throw new InvalidArgumentException('Unknown chain.');
    }
    $path = KIP_TOKEN_CACHE_DIR . '/' . $chain . '.json';
    $cached = is_file($path) ? json_decode((string) @file_get_contents($path), true) : null;
    if (is_array($cached) && @filemtime($path) >= time() - KIP_TOKEN_CACHE_TTL) {
        return $cached;
    }
    try {
        $rows = array_slice(kip_token_build($chain), 0, KIP_TOKEN_CATALOG_MAX);
        if ($rows === []) {
            throw new RuntimeException('Token source returned no tokens.');
        }
        $catalog = ['ok' => true, 'chain' => $chain, 'updatedAt' => time(), 'tokens' => $rows];
        if (!is_dir(KIP_TOKEN_CACHE_DIR)) {
            @mkdir(KIP_TOKEN_CACHE_DIR, 0750, true);
        }
        $temp = $path . '.tmp';
        if (@file_put_contents($temp, json_encode($catalog, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX) !== false) {
            @rename($temp, $path);
        }
        return $catalog;
    } catch (Throwable $error) {
        if (is_array($cached)) {
            return $cached;
        }
        throw $error;
    }
}
