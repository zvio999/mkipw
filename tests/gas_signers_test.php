<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib.php';
require_once dirname(__DIR__) . '/rpc.php';
require_once dirname(__DIR__) . '/gas.php';

$result = kip_gas_signer_self_test();
$policy = kip_sanitize_gas_sponsorship([]);
if (
    count($policy) !== 17 ||
    !$policy['bep20']['enabled'] ||
    $policy['sol']['enabled'] ||
    $policy['sui']['chainId'] !== 784 ||
    $policy['zksync']['chainId'] !== 324 ||
    array_diff(array_keys($policy), array_keys(kip_gas_station_address_keys())) !== [] ||
    kip_gas_chain_key(59144) !== 'linea' ||
    kip_gas_chain_key(534352) !== 'scroll' ||
    kip_gas_chain_key(324) !== 'zksync' ||
    kip_gas_chain_key(784) !== 'sui' ||
    !isset(kip_evm_gas_chains()[59144], kip_evm_gas_chains()[534352], kip_evm_gas_chains()[324])
) {
    throw new RuntimeException('Gas policy defaults failed.');
}

echo 'All gas signer fixtures passed: ' . implode(', ', $result['checks']) . "\n";
