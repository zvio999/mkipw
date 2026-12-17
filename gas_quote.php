<?php

declare(strict_types=1);

if (!defined('KIP_DATA_DIR')) {
    http_response_code(403);
    exit;
}

const KIP_GAS_PRICES_CACHE = KIP_DATA_DIR . '/gas-prices.json';
const KIP_GAS_QUOTE_LIMITS = KIP_DATA_DIR . '/gas-quote-limits.json';
const KIP_GAS_PRICE_FRESH_SECONDS = 120;
const KIP_GAS_PRICE_STALE_SECONDS = 86400;
const KIP_GAS_QUOTES_PER_MINUTE = 30;

// Client signing constants these estimates must match (src/services/*Wallet.ts).
const KIP_EVM_CLIENT_GAS_LIMIT_PCT = '115';
const KIP_TRON_USDT = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';
const KIP_TRON_USDT_NEW_HOLDER_ENERGY = '130285';
const KIP_TRON_TRC20_TX_BYTES = 345;
const KIP_SOL_SIGNATURE_FEE_LAMPORTS = '5000';
const KIP_SOL_TOKEN_ACCOUNT_BYTES = 165;
const KIP_TON_JETTON_FORWARD_NANO = '50000000';
const KIP_TON_WALLET_FEE_NANO = '6000000';
const KIP_TON_DEPLOY_FEE_NANO = '4000000';
const KIP_APT_CLIENT_MAX_GAS = '20000';
const KIP_APT_CLIENT_GAS_PRICE = '100';
const KIP_NEAR_USDT = 'usdt.tether-token.near';
const KIP_NEAR_CALL_GAS = '30000000000000';
const KIP_NEAR_TX_OVERHEAD_GAS = '5000000000000';
const KIP_NEAR_STORAGE_DEPOSIT_YOCTO = '1250000000000000000000';
const KIP_NEAR_YOCTO_PER_BYTE = '10000000000000000000';
const KIP_NEAR_IMPLICIT_ACCOUNT_BYTES = '182';
const KIP_DOT_USDT_ASSET_ID = '1984';
const KIP_DOT_EXISTENTIAL_DEPOSIT = '100000000';
const KIP_DOT_FALLBACK_FEE = '20000000';
const KIP_SUI_COMPUTATION_UNITS = '1000';
const KIP_SUI_TRANSFER_STORAGE_MIST = '5928000';
const KIP_SUI_CLIENT_MIN_BUDGET = '2000000';

function kip_gas_mode(array $policy): string
{
    return ($policy['mode'] ?? KIP_GAS_MODE_DYNAMIC) === KIP_GAS_MODE_FIXED ? KIP_GAS_MODE_FIXED : KIP_GAS_MODE_DYNAMIC;
}

/** Optional estimation hints from the client; anything malformed is dropped. */
function kip_gas_hints_from_input(array $input): array
{
    $hints = ['exactFee' => !empty($input['exactFee'])];
    $tx = is_array($input['tx'] ?? null) ? $input['tx'] : [];
    $to = trim((string) ($tx['to'] ?? ''));
    if (preg_match('/^0x[a-fA-F0-9]{40}$/', $to) === 1) {
        $hints['to'] = $to;
        $data = trim((string) ($tx['data'] ?? '0x'));
        $hex = substr($data, 2);
        $hints['data'] = str_starts_with($data, '0x') && strlen($hex) % 2 === 0 && strlen($hex) <= 49152
            && ($hex === '' || ctype_xdigit($hex)) ? $data : '0x';
        $value = trim((string) ($tx['value'] ?? '0'));
        $hints['value'] = preg_match('/^\d{1,78}$/', $value) === 1 ? $value : '0';
    }
    $token = trim((string) ($input['tokenAddress'] ?? ''));
    if ($token !== '' && strlen($token) <= 160 && preg_match('/^[A-Za-z0-9:._\-]+$/', $token) === 1) {
        $hints['tokenAddress'] = $token;
    }
    $recipient = trim((string) ($input['recipient'] ?? ''));
    if ($recipient !== '' && strlen($recipient) <= 128 && preg_match('/^[A-Za-z0-9._\-]+$/', $recipient) === 1) {
        $hints['recipient'] = $recipient;
    }
    $amount = trim((string) ($input['amountRaw'] ?? ''));
    if (preg_match('/^[1-9]\d{0,77}$/', $amount) === 1) {
        $hints['amountRaw'] = $amount;
    }
    return $hints;
}

function kip_gas_ceil_pct(string $value, int $pct): string
{
    return kip_dec_div(kip_dec_add(kip_dec_mul($value, (string) $pct), '99'), '100');
}

function kip_gas_max(string $a, string $b): string
{
    return kip_dec_cmp($a, $b) >= 0 ? $a : $b;
}

function kip_gas_min(string $a, string $b): string
{
    return kip_dec_cmp($a, $b) <= 0 ? $a : $b;
}

function kip_gas_pad32(string $hexNo0x): string
{
    return str_pad(strtolower($hexNo0x), 64, '0', STR_PAD_LEFT);
}

// ---------- Prices / USD cap ----------

function kip_gas_price_symbol(string $chainKey): ?string
{
    return match ($chainKey) {
        'bep20' => 'BNBUSDT',
        'ethereum', 'base', 'arbitrum', 'optimism', 'linea', 'scroll', 'zksync' => 'ETHUSDT',
        'avalanche' => 'AVAXUSDT',
        'polygon' => 'POLUSDT',
        'plasma' => 'XPLUSDT',
        'tron' => 'TRXUSDT',
        'sol' => 'SOLUSDT',
        'ton' => 'TONUSDT',
        'apt' => 'APTUSDT',
        'near' => 'NEARUSDT',
        'dot' => 'DOTUSDT',
        'sui' => 'SUIUSDT',
        default => null,
    };
}

/** Live native-coin USD price (Binance), cached; returns null when no usable price exists. */
function kip_gas_native_usd_price(string $chainKey): ?array
{
    $symbol = kip_gas_price_symbol($chainKey);
    if ($symbol === null) {
        return null;
    }
    $cache = [];
    if (is_file(KIP_GAS_PRICES_CACHE)) {
        $decoded = json_decode((string) file_get_contents(KIP_GAS_PRICES_CACHE), true);
        $cache = is_array($decoded) ? $decoded : [];
    }
    $cached = is_array($cache[$symbol] ?? null) ? $cache[$symbol] : null;
    $cachedAge = $cached !== null ? time() - (int) ($cached['fetchedAt'] ?? 0) : PHP_INT_MAX;
    if ($cached !== null && $cachedAge <= KIP_GAS_PRICE_FRESH_SECONDS) {
        return ['price' => (string) $cached['price'], 'fetchedAt' => (int) $cached['fetchedAt'], 'stale' => false];
    }
    try {
        $res = kip_http_json('https://api.binance.com/api/v3/ticker/price?symbol=' . rawurlencode($symbol), null, [], 6);
        $price = is_array($res['json']) ? trim((string) ($res['json']['price'] ?? '')) : '';
        if ($res['status'] === 200 && preg_match('/^\d+(?:\.\d+)?$/', $price) === 1 && (float) $price > 0) {
            $cache[$symbol] = ['price' => $price, 'fetchedAt' => time()];
            if (!is_dir(KIP_DATA_DIR)) {
                mkdir(KIP_DATA_DIR, 0750, true);
            }
            file_put_contents(KIP_GAS_PRICES_CACHE, json_encode($cache) . "\n", LOCK_EX);
            return ['price' => $price, 'fetchedAt' => time(), 'stale' => false];
        }
    } catch (Throwable $e) {
        // Fall back to the last cached price below.
    }
    if ($cached !== null && $cachedAge <= KIP_GAS_PRICE_STALE_SECONDS) {
        return ['price' => (string) $cached['price'], 'fetchedAt' => (int) $cached['fetchedAt'], 'stale' => true];
    }
    return null;
}

/** "612.34" => integer string scaled by 10^$scale (truncated). */
function kip_gas_scale_decimal(string $value, int $scale): string
{
    $value = trim($value);
    if (preg_match('/^(\d+)(?:\.(\d+))?$/', $value, $m) !== 1) {
        return '0';
    }
    $fraction = substr(str_pad($m[2] ?? '', $scale, '0'), 0, $scale);
    return ltrim($m[1] . $fraction, '0') ?: '0';
}

function kip_gas_raw_to_usd(string $raw, int $decimals, string $price): string
{
    $micro = kip_dec_div(kip_dec_mul($raw, kip_gas_scale_decimal($price, 8)), '1' . str_repeat('0', $decimals));
    return kip_format_gas_balance($micro, 8, 6);
}

/** Smallest-unit cap equivalent to $maxUsd at the live price, or null when no cap applies. */
function kip_gas_usd_cap(string $chainKey, string $maxUsd): array
{
    if ($maxUsd === '') {
        return ['capRaw' => null, 'price' => null, 'note' => 'No USD cap set.'];
    }
    $price = kip_gas_native_usd_price($chainKey);
    if ($price === null) {
        return ['capRaw' => null, 'price' => null, 'note' => 'USD price unavailable; only Maximum top-up applies.'];
    }
    $priceScaled = kip_gas_scale_decimal($price['price'], 8);
    if (kip_dec_cmp($priceScaled, '0') <= 0) {
        return ['capRaw' => null, 'price' => null, 'note' => 'USD price unavailable; only Maximum top-up applies.'];
    }
    $decimals = kip_gas_chain_decimals($chainKey);
    $capRaw = kip_dec_div(
        kip_dec_mul(kip_gas_scale_decimal($maxUsd, 8), '1' . str_repeat('0', $decimals)),
        $priceScaled
    );
    return ['capRaw' => $capRaw, 'price' => $price, 'note' => $price['stale'] ? 'Using last cached price.' : ''];
}

// ---------- Native balances ----------

function kip_gas_native_balance_raw(string $chainKey, int $chainId, string $address): string
{
    if (in_array($chainKey, kip_evm_gas_chain_keys(), true)) {
        if (preg_match('/^0x[a-fA-F0-9]{40}$/', $address) !== 1) {
            throw new InvalidArgumentException('userAddress is not a valid 0x address.');
        }
        return kip_bnb_balance_wei($address, $chainId);
    }
    switch ($chainKey) {
        case 'tron':
            $account = kip_tron_post('/wallet/getaccount', ['address' => $address, 'visible' => true]);
            return (string) ((int) ($account['balance'] ?? 0));
        case 'sol':
            $balance = kip_sol_rpc('getBalance', [$address, ['commitment' => 'confirmed']]);
            return (string) ((int) ($balance['value'] ?? 0));
        case 'ton':
            $account = kip_ton_api('/accounts/' . rawurlencode($address));
            return (string) ((int) ($account['balance'] ?? 0));
        case 'apt':
            $clean = strtolower(preg_replace('/^0x/i', '', $address) ?? '');
            return (string) kip_apt_balance_octas('0x' . str_pad($clean, 64, '0', STR_PAD_LEFT));
        case 'near':
            $account = kip_near_rpc('query', ['request_type' => 'view_account', 'finality' => 'final', 'account_id' => strtolower($address)]);
            return !empty($account['_unknown_account']) ? '0' : (string) ($account['amount'] ?? '0');
        case 'dot':
            $pub = kip_dot_decode_ss58($address);
            if ($pub === null) {
                throw new InvalidArgumentException('userAddress is not a valid Polkadot SS58 address.');
            }
            return kip_dot_account_info($pub)['free'];
        case 'sui':
            $normalized = kip_sui_normalize_address($address);
            if ($normalized === null) {
                throw new InvalidArgumentException('userAddress is not a valid Sui 0x address.');
            }
            return kip_sui_balance_mist($normalized);
    }
    throw new InvalidArgumentException('Unsupported chain.');
}

// ---------- One-transaction fee estimators ----------
// Each returns feeRaw (buffered) + reserveRaw (hard minimum the wallet must hold, not buffered).

function kip_gas_estimate(string $chainKey, int $chainId, string $userAddress, array $hints): array
{
    if (in_array($chainKey, kip_evm_gas_chain_keys(), true)) {
        return kip_gas_estimate_evm($chainId, $userAddress, $hints);
    }
    return match ($chainKey) {
        'tron' => kip_gas_estimate_tron($userAddress, $hints),
        'sol' => kip_gas_estimate_sol($hints),
        'ton' => kip_gas_estimate_ton($userAddress),
        'apt' => kip_gas_estimate_apt(),
        'near' => kip_gas_estimate_near($userAddress, $hints),
        'dot' => kip_gas_estimate_dot($userAddress, $hints),
        'sui' => kip_gas_estimate_sui(),
        default => throw new InvalidArgumentException('Unsupported chain.'),
    };
}

function kip_gas_estimate_evm(int $chainId, string $userAddress, array $hints): array
{
    $gasPriceHex = kip_rpc('eth_gasPrice', [], $chainId);
    if (!is_string($gasPriceHex)) {
        throw new RuntimeException('Could not read the network gas price.');
    }
    $gasPrice = kip_hex_to_dec($gasPriceHex);
    $baseFee = '0';
    try {
        $block = kip_rpc('eth_getBlockByNumber', ['latest', false], $chainId);
        if (is_array($block) && is_string($block['baseFeePerGas'] ?? null)) {
            $baseFee = kip_hex_to_dec($block['baseFeePerGas']);
        }
    } catch (Throwable $e) {
        $baseFee = '0';
    }
    // Same as ethers getFeeData(): 2 * baseFee + priority; BSC is always signed as legacy.
    if ($chainId !== 56 && kip_dec_cmp($baseFee, '0') > 0) {
        $priority = '1000000000';
        try {
            $prioHex = kip_rpc('eth_maxPriorityFeePerGas', [], $chainId);
            if (is_string($prioHex)) {
                $priority = kip_hex_to_dec($prioHex);
            }
        } catch (Throwable $e) {
            $priority = '1000000000';
        }
        $feePerGas = kip_dec_add(kip_dec_mul($baseFee, '2'), $priority);
        $pricing = 'eip1559';
    } else {
        $feePerGas = $gasPrice;
        $pricing = 'legacy';
    }

    $fallbackUnits = match ($chainId) {
        324 => '1500000',
        42161 => '300000',
        default => '65000',
    };
    $units = $fallbackUnits;
    $source = 'fallback';
    $data = (string) ($hints['data'] ?? '0x');
    if (isset($hints['to'])) {
        try {
            $call = ['from' => $userAddress, 'to' => $hints['to'], 'data' => $data];
            if (kip_dec_cmp((string) ($hints['value'] ?? '0'), '0') > 0) {
                $call['value'] = kip_dec_to_hex((string) $hints['value']);
            }
            $estHex = kip_rpc('eth_estimateGas', [$call], $chainId);
            if (is_string($estHex)) {
                $units = kip_dec_div(kip_dec_mul(kip_hex_to_dec($estHex), KIP_EVM_CLIENT_GAS_LIMIT_PCT), '100');
                $source = 'estimateGas';
            }
        } catch (Throwable $e) {
            $source = 'fallback';
        }
    }
    $fee = kip_dec_mul($units, $feePerGas);

    $l1Fee = '0';
    $txBytes = 120 + intdiv(max(0, strlen($data) - 2), 2);
    if ($chainId === 10 || $chainId === 8453 || $chainId === 534352) {
        $specs = kip_evm_gas_chains();
        $l1Fee = (string) ($specs[$chainId]['extraBufferWei'] ?? '0');
        try {
            if ($chainId === 534352) {
                $payload = str_repeat('ff', $txBytes);
                $callData = '0x49948e0e' . kip_gas_pad32('20') . kip_gas_pad32(dechex($txBytes))
                    . str_pad($payload, (int) ceil(strlen($payload) / 64) * 64, '0');
                $oracle = '0x5300000000000000000000000000000000000002';
            } else {
                $callData = '0xf1c7a58b' . kip_gas_pad32(dechex($txBytes));
                $oracle = '0x420000000000000000000000000000000000000F';
            }
            $res = kip_rpc('eth_call', [['to' => $oracle, 'data' => $callData], 'latest'], $chainId);
            if (is_string($res) && preg_match('/^0x[a-fA-F0-9]{64}$/', $res) === 1) {
                $l1Fee = kip_hex_to_dec($res);
            }
        } catch (Throwable $e) {
            // Keep the static L1 margin.
        }
        $fee = kip_dec_add($fee, $l1Fee);
    }

    return [
        'feeRaw' => $fee,
        'reserveRaw' => '0',
        'source' => $source,
        'detail' => [
            'gasUnits' => $units,
            'feePerGasWei' => $feePerGas,
            'pricing' => $pricing,
            'gasPriceWei' => $gasPrice,
            'l1FeeWei' => $l1Fee,
        ],
    ];
}

function kip_gas_tron_hex20(string $address): ?string
{
    $decoded = kip_base58_decode($address);
    if ($decoded === null || strlen($decoded) !== 25 || ord($decoded[0]) !== 0x41) {
        return null;
    }
    return bin2hex(substr($decoded, 1, 20));
}

function kip_gas_estimate_tron(string $userAddress, array $hints): array
{
    $energyFee = '100';
    $byteFee = '1000';
    $params = kip_tron_post('/wallet/getchainparameters', []);
    foreach ((array) ($params['chainParameter'] ?? []) as $param) {
        if (($param['key'] ?? '') === 'getEnergyFee' && isset($param['value'])) {
            $energyFee = (string) (int) $param['value'];
        } elseif (($param['key'] ?? '') === 'getTransactionFee' && isset($param['value'])) {
            $byteFee = (string) (int) $param['value'];
        }
    }

    $contract = isset($hints['tokenAddress']) && kip_gas_tron_hex20($hints['tokenAddress']) !== null
        ? $hints['tokenAddress']
        : KIP_TRON_USDT;
    $recipientHex = isset($hints['recipient']) ? kip_gas_tron_hex20($hints['recipient']) : null;
    $recipientKnown = $recipientHex !== null;
    if (!$recipientKnown) {
        // An address that holds no tokens prices the worst case (new holder storage slot).
        try {
            $recipientHex = kip_gas_tron_hex20(kip_tron_station_address(kip_gas_secret_hex(kip_non_evm_private_key_name(195))));
        } catch (Throwable $e) {
            $recipientHex = null;
        }
    }

    $energy = KIP_TRON_USDT_NEW_HOLDER_ENERGY;
    $source = 'fallback';
    if ($recipientHex !== null) {
        try {
            $amountHex = substr(kip_dec_to_hex((string) ($hints['amountRaw'] ?? '1')), 2);
            $sim = kip_tron_post('/wallet/triggerconstantcontract', [
                'owner_address' => $userAddress,
                'contract_address' => $contract,
                'function_selector' => 'transfer(address,uint256)',
                'parameter' => kip_gas_pad32($recipientHex) . kip_gas_pad32($amountHex),
                'visible' => true,
            ]);
            $used = (int) ($sim['energy_used'] ?? 0);
            if (!empty($sim['result']['result']) && $used > 0 && empty($sim['transaction']['ret'][0]['ret'])) {
                $energy = (string) $used;
                $source = 'triggerconstantcontract';
            }
        } catch (Throwable $e) {
            $source = 'fallback';
        }
    }

    $resource = kip_tron_post('/wallet/getaccountresource', ['address' => $userAddress, 'visible' => true]);
    $energyAvailable = max(0, (int) ($resource['EnergyLimit'] ?? 0) - (int) ($resource['EnergyUsed'] ?? 0));
    $bandwidthAvailable = max(0, (int) ($resource['freeNetLimit'] ?? 0) - (int) ($resource['freeNetUsed'] ?? 0))
        + max(0, (int) ($resource['NetLimit'] ?? 0) - (int) ($resource['NetUsed'] ?? 0));
    $energyShort = kip_gas_max('0', kip_dec_sub($energy, (string) $energyAvailable));
    $bandwidthCost = $bandwidthAvailable >= KIP_TRON_TRC20_TX_BYTES ? '0' : kip_dec_mul((string) KIP_TRON_TRC20_TX_BYTES, $byteFee);

    return [
        'feeRaw' => kip_dec_add(kip_dec_mul($energyShort, $energyFee), $bandwidthCost),
        'reserveRaw' => '0',
        'source' => $source,
        'detail' => [
            'energy' => $energy,
            'energyAvailable' => $energyAvailable,
            'sunPerEnergy' => $energyFee,
            'bandwidthCostSun' => $bandwidthCost,
            'recipientKnown' => $recipientKnown,
        ],
    ];
}

function kip_gas_estimate_sol(array $hints): array
{
    $rentMin = kip_sol_rpc('getMinimumBalanceForRentExemption', [0]);
    $rentMin = is_int($rentMin) ? (string) $rentMin : '890880';
    $needsAta = true;
    $source = 'worst-case';
    if (isset($hints['recipient'], $hints['tokenAddress'])) {
        try {
            $accounts = kip_sol_rpc('getTokenAccountsByOwner', [
                $hints['recipient'],
                ['mint' => $hints['tokenAddress']],
                ['encoding' => 'jsonParsed', 'commitment' => 'confirmed'],
            ]);
            $needsAta = empty($accounts['value']);
            $source = 'rpc';
        } catch (Throwable $e) {
            $needsAta = true;
        }
    }
    $ataRent = '0';
    if ($needsAta) {
        $rent = kip_sol_rpc('getMinimumBalanceForRentExemption', [KIP_SOL_TOKEN_ACCOUNT_BYTES]);
        $ataRent = is_int($rent) ? (string) $rent : '2039280';
    }
    return [
        'feeRaw' => KIP_SOL_SIGNATURE_FEE_LAMPORTS,
        // The fee payer must stay rent-exempt, and creating the recipient token account costs rent.
        'reserveRaw' => kip_dec_add($rentMin, $ataRent),
        'source' => $source,
        'detail' => [
            'signatureFee' => KIP_SOL_SIGNATURE_FEE_LAMPORTS,
            'rentExemptMinimum' => $rentMin,
            'createsRecipientTokenAccount' => $needsAta,
            'tokenAccountRent' => $ataRent,
        ],
    ];
}

function kip_gas_estimate_ton(string $userAddress): array
{
    $status = 'active';
    try {
        $account = kip_ton_api('/accounts/' . rawurlencode($userAddress));
        $status = (string) ($account['status'] ?? 'active');
    } catch (Throwable $e) {
        $status = 'unknown';
    }
    $deploys = $status !== 'active';
    return [
        'feeRaw' => kip_dec_add(KIP_TON_WALLET_FEE_NANO, $deploys ? KIP_TON_DEPLOY_FEE_NANO : '0'),
        // Value the app attaches to the jetton transfer; the unused part is refunded as excess.
        'reserveRaw' => KIP_TON_JETTON_FORWARD_NANO,
        'source' => 'model',
        'detail' => ['walletStatus' => $status, 'jettonForwardNano' => KIP_TON_JETTON_FORWARD_NANO],
    ];
}

function kip_gas_estimate_apt(): array
{
    $networkPrice = null;
    try {
        $res = kip_apt_api('/estimate_gas_price');
        $networkPrice = is_array($res) && isset($res['gas_estimate']) ? (string) (int) $res['gas_estimate'] : null;
    } catch (Throwable $e) {
        $networkPrice = null;
    }
    return [
        'feeRaw' => '0',
        // Aptos rejects a transaction unless balance >= max_gas_amount * gas_unit_price.
        'reserveRaw' => kip_dec_mul(KIP_APT_CLIENT_MAX_GAS, KIP_APT_CLIENT_GAS_PRICE),
        'source' => 'prologue',
        'detail' => [
            'maxGasAmount' => KIP_APT_CLIENT_MAX_GAS,
            'gasUnitPrice' => KIP_APT_CLIENT_GAS_PRICE,
            'networkGasEstimate' => $networkPrice,
        ],
    ];
}

function kip_gas_near_view(string $contract, string $method, array $args)
{
    $res = kip_near_rpc('query', [
        'request_type' => 'call_function',
        'finality' => 'final',
        'account_id' => $contract,
        'method_name' => $method,
        'args_base64' => base64_encode((string) json_encode($args)),
    ]);
    if (!is_array($res['result'] ?? null)) {
        throw new RuntimeException('NEAR view call failed.');
    }
    return json_decode(implode('', array_map('chr', $res['result'])), true);
}

function kip_gas_estimate_near(string $userAddress, array $hints): array
{
    $gasPrice = '100000000';
    try {
        $res = kip_near_rpc('gas_price', [null]);
        if (preg_match('/^\d+$/', (string) ($res['gas_price'] ?? '')) === 1) {
            $gasPrice = (string) $res['gas_price'];
        }
    } catch (Throwable $e) {
        $gasPrice = '100000000';
    }
    $account = kip_near_rpc('query', ['request_type' => 'view_account', 'finality' => 'final', 'account_id' => strtolower($userAddress)]);
    $storageBytes = !empty($account['_unknown_account'])
        ? KIP_NEAR_IMPLICIT_ACCOUNT_BYTES
        : (string) (int) ($account['storage_usage'] ?? KIP_NEAR_IMPLICIT_ACCOUNT_BYTES);

    $contract = isset($hints['tokenAddress']) ? strtolower($hints['tokenAddress']) : KIP_NEAR_USDT;
    $needsRegistration = true;
    $source = 'worst-case';
    if (isset($hints['recipient'])) {
        try {
            $balance = kip_gas_near_view($contract, 'storage_balance_of', ['account_id' => strtolower($hints['recipient'])]);
            $needsRegistration = !is_array($balance) || empty($balance['total']);
            $source = 'rpc';
        } catch (Throwable $e) {
            $needsRegistration = true;
        }
    }
    $calls = $needsRegistration ? 2 : 1;
    $gas = kip_dec_add(kip_dec_mul(KIP_NEAR_CALL_GAS, (string) $calls), KIP_NEAR_TX_OVERHEAD_GAS);
    $deposits = kip_dec_add('1', $needsRegistration ? KIP_NEAR_STORAGE_DEPOSIT_YOCTO : '0');
    $storageLock = kip_dec_mul($storageBytes, KIP_NEAR_YOCTO_PER_BYTE);
    return [
        'feeRaw' => kip_dec_mul($gas, $gasPrice),
        // Storage staking stays locked in the account; deposits are spent by the calls.
        'reserveRaw' => kip_dec_add($storageLock, $deposits),
        'source' => $source,
        'detail' => [
            'prepaidGas' => $gas,
            'gasPriceYocto' => $gasPrice,
            'storageLockYocto' => $storageLock,
            'registersRecipient' => $needsRegistration,
        ],
    ];
}

function kip_gas_estimate_dot(string $userAddress, array $hints): array
{
    $userPub = kip_dot_decode_ss58($userAddress);
    if ($userPub === null) {
        throw new InvalidArgumentException('userAddress is not a valid Polkadot SS58 address.');
    }
    $assetId = isset($hints['tokenAddress']) && preg_match('/^\d{1,9}$/', $hints['tokenAddress']) === 1
        ? $hints['tokenAddress']
        : KIP_DOT_USDT_ASSET_ID;
    $destPub = isset($hints['recipient']) ? kip_dot_decode_ss58($hints['recipient']) : null;
    $destPub ??= str_repeat("\x01", 32);

    $fee = KIP_DOT_FALLBACK_FEE;
    $source = 'fallback';
    try {
        $nonce = (string) kip_dot_account_info($userPub)['nonce'];
        $call = "\x32\x09" . kip_scale_compact($assetId) . "\x00" . $destPub
            . kip_scale_compact((string) ($hints['amountRaw'] ?? '1'));
        $extra = "\x00" . kip_scale_compact($nonce) . "\x00\x00\x00";
        $body = "\x84\x00" . $userPub . "\x00" . str_repeat("\x00", 64) . $extra . $call;
        $ext = kip_scale_compact((string) strlen($body)) . $body;
        try {
            $info = kip_dot_rpc('payment_queryInfo', ['0x' . bin2hex($ext)]);
            $partial = is_array($info) ? (string) ($info['partialFee'] ?? '') : '';
            if (preg_match('/^\d+$/', $partial) === 1) {
                $fee = $partial;
                $source = 'payment_queryInfo';
            }
        } catch (Throwable $e) {
            $hex = kip_dot_rpc('state_call', ['TransactionPaymentApi_query_info', '0x' . bin2hex($ext . pack('V', strlen($ext)))]);
            $bin = is_string($hex) ? hex2bin(preg_replace('/^0x/i', '', $hex) ?? '') : false;
            if ($bin !== false && strlen($bin) >= 16) {
                $fee = kip_read_u128_le($bin, strlen($bin) - 16);
                $source = 'TransactionPaymentApi';
            }
        }
    } catch (Throwable $e) {
        $source = 'fallback';
    }
    return [
        'feeRaw' => $fee,
        // Asset Hub accounts holding assets must keep the existential deposit.
        'reserveRaw' => KIP_DOT_EXISTENTIAL_DEPOSIT,
        'source' => $source,
        'detail' => ['partialFee' => $fee, 'existentialDeposit' => KIP_DOT_EXISTENTIAL_DEPOSIT, 'assetId' => $assetId],
    ];
}

function kip_gas_estimate_sui(): array
{
    $epoch = kip_sui_gql('{epoch{referenceGasPrice}}');
    $gasPrice = (string) ($epoch['epoch']['referenceGasPrice'] ?? '');
    if (preg_match('/^\d+$/', $gasPrice) !== 1) {
        throw new RuntimeException('Could not read the Sui reference gas price.');
    }
    // The app signs with budget = (computation + storage) * 1.2; the gas coin must cover that budget.
    $budget = kip_dec_div(
        kip_dec_mul(kip_dec_add(kip_dec_mul($gasPrice, KIP_SUI_COMPUTATION_UNITS), KIP_SUI_TRANSFER_STORAGE_MIST), '12'),
        '10'
    );
    $budget = kip_gas_max($budget, KIP_SUI_CLIENT_MIN_BUDGET);
    return [
        'feeRaw' => $budget,
        'reserveRaw' => '0',
        'source' => 'model',
        'detail' => ['referenceGasPrice' => $gasPrice, 'clientGasBudget' => $budget],
    ];
}

// ---------- Planning ----------

/** Balance installed apps (without exactFee) still wait for before sending. */
function kip_gas_legacy_floor(string $chainKey, array $estimate): string
{
    $gasPrice = (string) ($estimate['detail']['gasPriceWei'] ?? '0');
    $evm = static function (string $units, string $minimum) use ($gasPrice): string {
        return kip_gas_max(kip_gas_ceil_pct(kip_dec_mul($gasPrice, $units), 125), $minimum);
    };
    return match ($chainKey) {
        'bep20' => '200000000000000',
        'ethereum' => $evm('150000', '50000000000000'),
        'base', 'arbitrum', 'optimism', 'linea', 'scroll' => $evm('220000', '30000000000000'),
        'zksync' => $evm('600000', '30000000000000'),
        'avalanche' => $evm('150000', '4000000000000000'),
        'polygon' => $evm('150000', '25000000000000000'),
        'plasma' => $evm('150000', '10000000000000000'),
        'tron' => '15000000',
        'sol' => '5000000',
        'ton' => '100000000',
        'apt' => '2000000',
        'near' => '5000000000000000000000',
        'dot' => '200000000',
        'sui' => '10000000',
        default => '0',
    };
}

function kip_gas_dynamic_plan(string $chainKey, array $policy, string $userBalance, array $estimate, bool $exactClient): array
{
    $bufferPct = (int) ($policy['bufferPct'] ?? KIP_GAS_DEFAULT_BUFFER_PCT);
    $required = kip_dec_add(kip_gas_ceil_pct($estimate['feeRaw'], 100 + $bufferPct), $estimate['reserveRaw']);
    $target = $required;
    $legacyFloor = null;
    if (!$exactClient) {
        $legacyFloor = kip_gas_legacy_floor($chainKey, $estimate);
        $target = kip_gas_max($target, $legacyFloor);
    }

    $capRaw = (string) $policy['maxTopupRaw'];
    $capSource = 'maxTopupRaw';
    $usd = kip_gas_usd_cap($chainKey, (string) ($policy['maxUsd'] ?? ''));
    if ($usd['capRaw'] !== null && kip_dec_cmp($usd['capRaw'], $capRaw) < 0) {
        $capRaw = $usd['capRaw'];
        $capSource = 'maxUsd';
    }

    $deficitRequired = kip_gas_max('0', kip_dec_sub($required, $userBalance));
    $deficitTarget = kip_gas_max('0', kip_dec_sub($target, $userBalance));
    return [
        'mode' => KIP_GAS_MODE_DYNAMIC,
        'send' => kip_dec_cmp($deficitTarget, '0') > 0,
        'withinCap' => kip_dec_cmp($deficitRequired, $capRaw) <= 0,
        'amountRaw' => kip_gas_min($deficitTarget, $capRaw),
        'requiredRaw' => $target,
        'exactRequiredRaw' => $required,
        'legacyFloorRaw' => $legacyFloor,
        'estimatedFeeRaw' => $estimate['feeRaw'],
        'reserveRaw' => $estimate['reserveRaw'],
        'bufferPct' => $bufferPct,
        'capRaw' => $capRaw,
        'capSource' => $capSource,
        'usdCapNote' => $usd['note'],
        'priceUsd' => $usd['price']['price'] ?? null,
        'estimateSource' => $estimate['source'],
        'estimateDetail' => $estimate['detail'],
        'userBalanceRaw' => $userBalance,
    ];
}

/** Public fields of a plan that clients use to know which balance is enough. */
function kip_gas_plan_fields(array $plan): array
{
    return [
        'mode' => $plan['mode'],
        'requiredRaw' => $plan['requiredRaw'],
        'estimatedFeeRaw' => $plan['estimatedFeeRaw'],
        'reserveRaw' => $plan['reserveRaw'],
        'bufferPct' => $plan['bufferPct'],
    ];
}

/** Dynamic-mode decision used by every request handler; null means use the fixed-target logic. */
function kip_gas_dynamic_decision(string $chainKey, int $chainId, array $policy, string $userAddress, string $userBalance, array $hints, string $symbol): ?array
{
    if (kip_gas_mode($policy) !== KIP_GAS_MODE_DYNAMIC) {
        return null;
    }
    $estimate = kip_gas_estimate($chainKey, $chainId, $userAddress, $hints);
    $plan = kip_gas_dynamic_plan($chainKey, $policy, $userBalance, $estimate, !empty($hints['exactFee']));
    if ($plan['send'] && !$plan['withinCap']) {
        throw new InvalidArgumentException(
            'The ' . $symbol . ' network fee is above the sponsorship cap right now. Try again shortly or add a little ' . $symbol . '.'
        );
    }
    return $plan;
}

function kip_gas_quote_rate_allow(string $ip): bool
{
    if (!is_dir(KIP_DATA_DIR)) {
        mkdir(KIP_DATA_DIR, 0750, true);
    }
    $fh = fopen(KIP_GAS_QUOTE_LIMITS, 'c+');
    if ($fh === false) {
        return true;
    }
    flock($fh, LOCK_EX);
    $store = json_decode((string) stream_get_contents($fh), true);
    $store = is_array($store) ? $store : [];
    $cutoff = time() - 60;
    foreach ($store as $key => $hits) {
        $store[$key] = array_values(array_filter((array) $hits, static fn($ts) => is_int($ts) && $ts >= $cutoff));
        if ($store[$key] === []) {
            unset($store[$key]);
        }
    }
    $hits = $store[$ip] ?? [];
    $allowed = count($hits) < KIP_GAS_QUOTES_PER_MINUTE;
    if ($allowed) {
        $store[$ip][] = time();
    }
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($store) . "\n");
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    return $allowed;
}

/** Read-only preview of what a gas request would send right now. */
function kip_gas_quote(int $chainId, string $userAddress, array $hints): array
{
    $chainKey = kip_gas_chain_key($chainId);
    if ($chainKey === null) {
        throw new InvalidArgumentException('Gas sponsorship is not supported on chainId ' . $chainId . '.');
    }
    $policy = kip_gas_policy($chainId);
    $decimals = kip_gas_chain_decimals($chainKey);
    $symbol = (string) $policy['symbol'];

    $balance = '0';
    $estimateAddress = $userAddress;
    if ($userAddress !== '') {
        $balance = kip_gas_native_balance_raw($chainKey, $chainId, $userAddress);
    } else {
        $stations = kip_all_gas_station_addresses();
        $estimateAddress = (string) ($stations[kip_gas_station_address_keys()[$chainKey]] ?? '');
        if ($estimateAddress === '') {
            throw new InvalidArgumentException('Pass userAddress; the sponsor wallet for this chain is not configured.');
        }
    }

    $estimate = kip_gas_estimate($chainKey, $chainId, $estimateAddress, $hints);
    $plan = kip_gas_dynamic_plan($chainKey, $policy, $balance, $estimate, !empty($hints['exactFee']));
    $mode = kip_gas_mode($policy);
    $format = static fn(?string $raw): ?string => $raw === null ? null : kip_format_gas_balance($raw, $decimals, 12);
    $price = $plan['priceUsd'] ?? (kip_gas_native_usd_price($chainKey)['price'] ?? null);
    $usd = static fn(?string $raw): ?string => $raw === null || $price === null ? null : kip_gas_raw_to_usd($raw, $decimals, (string) $price);

    if ($mode === KIP_GAS_MODE_DYNAMIC) {
        $wouldSend = $plan['send'] && $plan['withinCap'];
        $topup = $wouldSend ? $plan['amountRaw'] : '0';
        $blocked = $plan['send'] && !$plan['withinCap'] ? 'Network fee is above the sponsorship cap.' : null;
    } else {
        $below = kip_dec_cmp($balance, (string) $policy['thresholdRaw']) < 0;
        $target = kip_gas_min((string) $policy['topupRaw'], (string) $policy['maxTopupRaw']);
        $topup = $below ? kip_gas_max('0', kip_dec_sub($target, $balance)) : '0';
        $wouldSend = kip_dec_cmp($topup, '0') > 0;
        $blocked = null;
    }

    return [
        'ok' => true,
        'chain' => $chainKey,
        'chainId' => $chainId,
        'symbol' => $symbol,
        'decimals' => $decimals,
        'enabled' => (bool) $policy['enabled'],
        'mode' => $mode,
        'exactClient' => !empty($hints['exactFee']),
        'userBalanceRaw' => $balance,
        'userBalance' => $format($balance),
        'estimate' => [
            'source' => $estimate['source'],
            'feeRaw' => $estimate['feeRaw'],
            'fee' => $format($estimate['feeRaw']),
            'reserveRaw' => $estimate['reserveRaw'],
            'reserve' => $format($estimate['reserveRaw']),
            'detail' => $estimate['detail'],
        ],
        'bufferPct' => $plan['bufferPct'],
        'requiredRaw' => $plan['exactRequiredRaw'],
        'required' => $format($plan['exactRequiredRaw']),
        'requiredUsd' => $usd($plan['exactRequiredRaw']),
        'legacyFloorRaw' => $plan['legacyFloorRaw'],
        'topupRaw' => $topup,
        'topup' => $format($topup),
        'topupUsd' => $usd($topup),
        'wouldSend' => $wouldSend,
        'blocked' => $blocked,
        'caps' => [
            'maxTopupRaw' => (string) $policy['maxTopupRaw'],
            'maxTopup' => $format((string) $policy['maxTopupRaw']),
            'maxUsd' => $policy['maxUsd'] !== '' ? $policy['maxUsd'] : null,
            'effectiveCapRaw' => $plan['capRaw'],
            'effectiveCap' => $format($plan['capRaw']),
            'effectiveCapUsd' => $usd($plan['capRaw']),
            'capSource' => $plan['capSource'],
            'note' => $plan['usdCapNote'],
        ],
        'priceUsd' => $price,
    ];
}
