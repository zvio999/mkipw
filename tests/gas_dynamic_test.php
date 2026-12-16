<?php

declare(strict_types=1);

require __DIR__ . '/../lib.php';
require __DIR__ . '/../rpc.php';
require __DIR__ . '/../gas.php';

$failures = [];
$check = static function (string $name, bool $passed) use (&$failures): void {
    if (!$passed) {
        $failures[] = $name;
    }
};

$policy = kip_sanitize_gas_sponsorship([])['tron'];
$check('default mode is dynamic', $policy['mode'] === 'dynamic' && $policy['bufferPct'] === 20 && $policy['maxUsd'] === '');
$sanitized = kip_sanitize_gas_sponsorship(['tron' => ['mode' => 'fixed', 'bufferPct' => '999', 'maxUsd' => '1.2345']])['tron'];
$check('sanitize mode/buffer/usd', $sanitized['mode'] === 'fixed' && $sanitized['bufferPct'] === 200 && $sanitized['maxUsd'] === '1.2345');
$check('reject bad usd', kip_sanitize_gas_sponsorship(['tron' => ['maxUsd' => '-1']])['tron']['maxUsd'] === '');

$estimate = ['feeRaw' => '6425600', 'reserveRaw' => '0', 'source' => 'test', 'detail' => []];

// Exact client with 2 TRX: needs ceil(6.4256 * 1.2) = 7.71072 TRX, receives exactly the deficit.
$plan = kip_gas_dynamic_plan('tron', $policy, '2000000', $estimate, true);
$check('exact required', $plan['requiredRaw'] === '7710720');
$check('exact deficit', $plan['send'] && $plan['withinCap'] && $plan['amountRaw'] === '5710720');

// Already enough: nothing sent.
$plan = kip_gas_dynamic_plan('tron', $policy, '8000000', $estimate, true);
$check('no top-up when funded', !$plan['send']);

// Older app (no exactFee) still waits for its 15 TRX reserve.
$plan = kip_gas_dynamic_plan('tron', $policy, '2000000', $estimate, false);
$check('legacy floor', $plan['requiredRaw'] === '15000000' && $plan['amountRaw'] === '13000000');

// Fee above the hard cap: refuse instead of sending too little.
$tight = ['maxTopupRaw' => '5000000'] + $policy;
$plan = kip_gas_dynamic_plan('tron', $tight, '0', $estimate, true);
$check('cap blocks', $plan['send'] && !$plan['withinCap']);

// Legacy floor above the cap is clamped to the cap when the exact need fits.
$legacyTight = ['maxTopupRaw' => '10000000'] + $policy;
$plan = kip_gas_dynamic_plan('tron', $legacyTight, '0', $estimate, false);
$check('legacy clamp', $plan['withinCap'] && $plan['amountRaw'] === '10000000');

// Reserve is added without buffer (Solana rent / DOT existential deposit).
$dot = kip_sanitize_gas_sponsorship([])['dot'];
$plan = kip_gas_dynamic_plan('dot', $dot, '0', ['feeRaw' => '8906209', 'reserveRaw' => '100000000', 'source' => 'test', 'detail' => []], true);
$check('reserve unbuffered', $plan['requiredRaw'] === '110687451');

// EVM legacy floor follows the client formula with a 25% price margin.
$eth = kip_sanitize_gas_sponsorship([])['ethereum'];
$plan = kip_gas_dynamic_plan('ethereum', $eth, '0', ['feeRaw' => '1000', 'reserveRaw' => '0', 'source' => 'test', 'detail' => ['gasPriceWei' => '1000000000']], false);
$check('evm legacy floor', $plan['requiredRaw'] === '187500000000000');

$check('usd scale', kip_gas_scale_decimal('612.34', 8) === '61234000000' && kip_gas_raw_to_usd('1000000000000000000', 18, '612.34') === '612.34');
$check('hints', kip_gas_hints_from_input(['exactFee' => 1, 'tx' => ['to' => '0x55d398326f99059fF775485246999027B3197955', 'data' => '0xzz']])['data'] === '0x');

if ($failures !== []) {
    fwrite(STDERR, 'Failed: ' . implode(', ', $failures) . "\n");
    exit(1);
}
echo "All dynamic gas plan checks passed.\n";
