<?php
/**
 * Kip wallet admin dashboard. Upload this folder to cPanel as /admin-panel.
 * First visit: create a password. Public app config is always GET /api.php.
 */

declare(strict_types=1);

require __DIR__ . '/lib.php';
require_once __DIR__ . '/rpc.php';
require_once __DIR__ . '/gas.php';
require_once __DIR__ . '/history.php';
require_once __DIR__ . '/fee_history.php';

session_name('KIPADMINSESS');
session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
    'cookie_secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    'use_strict_mode' => true,
]);

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}

$flash = '';
$flashError = '';
$rpcTest = null;
$indexerTest = null;
$needsSetup = !kip_password_exists();
$loggedIn = !empty($_SESSION['kip_admin']);

function kip_csrf_ok(): bool
{
    return isset($_POST['csrf'], $_SESSION['csrf'])
        && hash_equals($_SESSION['csrf'], (string) $_POST['csrf']);
}

function kip_token_from_post(): array
{
    $symbol = strtoupper(trim((string) ($_POST['symbol'] ?? '')));
    $contract = trim((string) ($_POST['contractAddress'] ?? ''));
    $id = trim((string) ($_POST['id'] ?? ''));
    if ($id === '') {
        $id = $contract === ''
            ? strtolower($symbol) . '-native'
            : 'bep20-' . strtolower($symbol);
    }
    return [
        'id' => $id,
        'symbol' => $symbol,
        'name' => trim((string) ($_POST['name'] ?? '')),
        'contractAddress' => $contract,
        'decimals' => max(0, min(36, (int) ($_POST['decimals'] ?? 18))),
        'logoUrl' => trim((string) ($_POST['logoUrl'] ?? '')),
        'enabled' => isset($_POST['enabled']),
    ];
}

if (($_GET['ajax'] ?? '') === 'fee_history') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (!$loggedIn) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Log in again.']);
        exit;
    }
    try {
        $result = kip_fee_history(trim((string) ($_GET['chain'] ?? '')));
    } catch (Throwable $error) {
        $result = ['ok' => false, 'chain' => (string) ($_GET['chain'] ?? ''), 'error' => $error->getMessage()];
    }
    echo json_encode($result, JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && kip_csrf_ok()) {
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'setup' && $needsSetup) {
        $password = (string) ($_POST['password'] ?? '');
        $confirm = (string) ($_POST['confirm'] ?? '');
        if (strlen($password) < 10) {
            $flashError = 'Password must be at least 10 characters.';
        } elseif ($password !== $confirm) {
            $flashError = 'Passwords do not match.';
        } else {
            kip_set_password($password);
            $_SESSION['kip_admin'] = true;
            session_regenerate_id(true);
            $needsSetup = false;
            $loggedIn = true;
            $flash = 'Admin password saved. Keep it offline — it is never sent to the wallet app.';
        }
    } elseif ($action === 'login' && !$needsSetup) {
        $password = (string) ($_POST['password'] ?? '');
        $attempts = (int) ($_SESSION['login_attempts'] ?? 0);
        if ($attempts >= 8) {
            $flashError = 'Too many attempts. Wait a minute and try again.';
        } elseif (kip_verify_password($password)) {
            $_SESSION['login_attempts'] = 0;
            $_SESSION['kip_admin'] = true;
            session_regenerate_id(true);
            $loggedIn = true;
        } else {
            $_SESSION['login_attempts'] = $attempts + 1;
            $flashError = 'Wrong password.';
        }
    } elseif ($action === 'logout' && $loggedIn) {
        $_SESSION = [];
        session_destroy();
        header('Location: index.php');
        exit;
    } elseif ($loggedIn) {
        $config = kip_load_config();

        if ($action === 'save_wallets') {
            $config['wallets'] = [
                'merchantVaultAddress' => trim((string) ($_POST['merchantVaultAddress'] ?? '')),
                'gasStationAddress' => trim((string) ($_POST['gasStationAddress'] ?? '')),
                'relayerContract' => trim((string) ($_POST['relayerContract'] ?? '')),
            ];
            kip_save_config($config);
            $flash = 'Wallet addresses saved. The gas-station private key stays in data/gas-station.env and is never shown here.';
        } elseif ($action === 'save_gas_sponsorship') {
            $defaults = kip_default_gas_sponsorship();
            $posted = isset($_POST['gas']) && is_array($_POST['gas']) ? $_POST['gas'] : [];
            $next = [];
            foreach ($defaults as $chainKey => $chainDefaults) {
                $row = isset($posted[$chainKey]) && is_array($posted[$chainKey]) ? $posted[$chainKey] : [];
                $row['enabled'] = isset($row['enabled']);
                $next[$chainKey] = array_merge($chainDefaults, $row);
            }
            $config['gasSponsorship'] = kip_sanitize_gas_sponsorship($next);
            kip_save_config($config);
            $flash = 'Gas sponsorship settings saved. Enable a chain only after its displayed sponsor address is funded and tested.';
        } elseif ($action === 'save_relayer') {
            $posted = isset($_POST['relayer']) && is_array($_POST['relayer']) ? $_POST['relayer'] : [];
            $posted['chains']['bep20']['enabled'] = isset($posted['chains']['bep20']['enabled']);
            $postedTokens = $posted['chains']['bep20']['tokens'] ?? [];
            if (is_array($postedTokens)) {
                foreach ($postedTokens as &$tokenRow) {
                    if (is_array($tokenRow)) {
                        $tokenRow['enabled'] = isset($tokenRow['enabled']);
                        $tokenRow['stableUsd'] = isset($tokenRow['stableUsd']);
                        $tokenRow['permitEnabled'] = isset($tokenRow['permitEnabled']);
                    }
                }
                unset($tokenRow);
            }
            $posted['chains']['bep20']['tokens'] = $postedTokens;
            $config['relayer'] = kip_sanitize_relayer($posted);
            kip_save_config($config);
            $flash = 'Relayer V1/V2 settings saved.';
        } elseif ($action === 'save_fee') {
            $postedFees = isset($_POST['fees']) && is_array($_POST['fees'])
                ? $_POST['fees']
                : [];
            $nextFees = [];
            foreach (kip_managed_chains() as $chainKey => $_chainName) {
                $row = isset($postedFees[$chainKey]) && is_array($postedFees[$chainKey])
                    ? $postedFees[$chainKey]
                    : [];
                $row['enabled'] = isset($row['enabled']);
                $nextFees[$chainKey] = kip_sanitize_service_fee($row);
            }
            $config['serviceFees'] = $nextFees;
            $config['serviceFee'] = $nextFees['bep20'];
            kip_save_config($config);
            $flash = 'Per-chain service fee settings saved.';
        } elseif ($action === 'save_rpc') {
            $fallbacks = preg_split('/\r\n|\r|\n/', (string) ($_POST['fallbacks'] ?? '')) ?: [];
            $fallbacks = array_values(array_filter(array_map('trim', $fallbacks)));
            $config['rpcUrls'] = [
                'primary' => trim((string) ($_POST['primary'] ?? '')),
                'fallbacks' => $fallbacks,
            ];
            kip_save_config($config);
            $flash = 'RPC endpoints saved. Online wallets pick this up on the next launch.';
        } elseif ($action === 'test_rpc') {
            $url = trim((string) ($_POST['testUrl'] ?? ''));
            $rpcTest = kip_test_rpc($url);
        } elseif ($action === 'save_indexer') {
            try {
                $clear = isset($_POST['clearKey']);
                $key = trim((string) ($_POST['alchemyKey'] ?? ''));
                if (!$clear && $key === '') {
                    $flashError = 'Paste the Alchemy API key, or tick "Remove key".';
                } else {
                    kip_save_alchemy_key($clear ? '' : $key);
                    $flash = $clear
                        ? 'Alchemy key removed. Wallets fall back to free explorers.'
                        : 'Alchemy key saved. It stays on the server in data/indexer.env.';
                }
            } catch (Throwable $error) {
                $flashError = $error->getMessage();
            }
        } elseif ($action === 'save_etherscan') {
            try {
                $clear = isset($_POST['clearKey']);
                $key = trim((string) ($_POST['etherscanKey'] ?? ''));
                if (!$clear && $key === '') {
                    $flashError = 'Paste the Etherscan API key, or tick "Remove key".';
                } else {
                    kip_save_etherscan_key($clear ? '' : $key);
                    $flash = $clear
                        ? 'Etherscan key removed. Plasma history falls back to a recent-block chain scan.'
                        : 'Etherscan key saved. It stays on the server in data/etherscan.env.';
                }
            } catch (Throwable $error) {
                $flashError = $error->getMessage();
            }
        } elseif ($action === 'test_indexer') {
            $indexerTest = [];
            foreach (array_merge(array_keys(kip_history_networks()), array_keys(kip_history_explorer_networks())) as $networkKey) {
                try {
                    $result = kip_wallet_history($networkKey, '0xF977814e90dA44bFA03b6295A0616a897441aceC');
                    $indexerTest[$networkKey] = !empty($result['ok'])
                        ? count($result['transfers']) . ' transfers' . (isset($result['source']) ? ' (' . $result['source'] . ')' : '')
                        : (string) ($result['error'] ?? 'failed');
                } catch (Throwable $error) {
                    $indexerTest[$networkKey] = $error->getMessage();
                }
            }
        } elseif ($action === 'add_token') {
            $token = kip_token_from_post();
            if ($token['symbol'] === '') {
                $flashError = 'Token symbol is required.';
            } else {
                $config['defaultTokens'][] = $token;
                kip_save_config($config);
                $flash = 'Token added.';
            }
        } elseif ($action === 'update_token') {
            $index = (int) ($_POST['index'] ?? -1);
            if (isset($config['defaultTokens'][$index])) {
                $config['defaultTokens'][$index] = kip_token_from_post();
                kip_save_config($config);
                $flash = 'Token updated.';
            }
        } elseif ($action === 'toggle_token') {
            $index = (int) ($_POST['index'] ?? -1);
            if (isset($config['defaultTokens'][$index])) {
                $config['defaultTokens'][$index]['enabled'] = empty($config['defaultTokens'][$index]['enabled']);
                kip_save_config($config);
                $flash = 'Token visibility updated.';
            }
        } elseif ($action === 'delete_token') {
            $index = (int) ($_POST['index'] ?? -1);
            if (isset($config['defaultTokens'][$index])) {
                array_splice($config['defaultTokens'], $index, 1);
                kip_save_config($config);
                $flash = 'Token removed.';
            }
        } elseif ($action === 'save_features') {
            $managedKeys = array_keys(kip_managed_chains());
            $postedChains = $_POST['enabledChains'] ?? [];
            $enabledChains = is_array($postedChains)
                ? array_values(array_intersect($managedKeys, array_map('strval', $postedChains)))
                : $managedKeys;
            if (empty($enabledChains)) {
                $enabledChains = $managedKeys;
            }
            $config['features'] = [
                'tapToPayEnabled' => isset($_POST['tapToPayEnabled']),
                'tapNoBiometricUsd' => kip_tap_no_biometric_usd($_POST['tapNoBiometricUsd'] ?? null),
                'customTokensEnabled' => isset($_POST['customTokensEnabled']),
                'coldSignSwitchVisible' => isset($_POST['coldSignSwitchVisible']),
                'searchBarVisible' => isset($_POST['searchBarVisible']),
                'allChainFiltersVisible' => isset($_POST['allChainFiltersVisible']),
                'sidePanelEnabled' => isset($_POST['sidePanelEnabled']),
                'web3ProviderEnabled' => isset($_POST['web3ProviderEnabled']),
                'enabledChains' => $enabledChains,
                'enabledChainsVersion' => KIP_ENABLED_CHAINS_VERSION,
            ];
            kip_save_config($config);
            $flash = 'Feature flags and enabled networks saved.';
        } elseif ($action === 'save_chain_rpc') {
            $managedKeys = array_keys(kip_managed_chains());
            $chainKey = trim((string) ($_POST['chainKey'] ?? ''));
            if (in_array($chainKey, $managedKeys, true)) {
                $lines = preg_split('/\r\n|\r|\n/', (string) ($_POST['chainRpcLines'] ?? '')) ?: [];
                $lines = array_values(array_filter(array_map('trim', $lines)));
                $map = (array) ($config['chainRpcUrls'] ?? []);
                if (empty($lines)) {
                    unset($map[$chainKey]);
                } else {
                    $map[$chainKey] = $lines;
                }
                $config['chainRpcUrls'] = $map;
                kip_save_config($config);
                $flash = 'RPC overrides saved for ' . $chainKey . '.';
            }
        } elseif ($action === 'add_chain_token') {
            $managedKeys = array_keys(kip_managed_chains());
            $chainKey = trim((string) ($_POST['chainKey'] ?? ''));
            $token = kip_token_from_post();
            if (!in_array($chainKey, $managedKeys, true)) {
                $flashError = 'Invalid chain selected.';
            } elseif ($token['symbol'] === '') {
                $flashError = 'Token symbol is required.';
            } else {
                $prefixMap = [
                    'bep20' => 'bep20', 'ethereum' => 'eth', 'base' => 'base',
                    'arbitrum' => 'arb', 'optimism' => 'op', 'avalanche' => 'avax',
                    'polygon' => 'polygon', 'tron' => 'tron', 'sol' => 'sol',
                    'dot' => 'dot', 'near' => 'near', 'ton' => 'ton', 'apt' => 'apt',
                ];
                $pfx = $prefixMap[$chainKey] ?? $chainKey;
                $token['id'] = $pfx . '-remote-' . strtolower($token['symbol']) . '-' . substr(md5($token['contractAddress'] ?: $token['symbol']), 0, 6);
                $map = (array) ($config['chainTokens'] ?? []);
                $list = isset($map[$chainKey]) && is_array($map[$chainKey]) ? $map[$chainKey] : [];
                $list[] = $token;
                $map[$chainKey] = $list;
                $config['chainTokens'] = $map;
                kip_save_config($config);
                $flash = 'Live token pushed to ' . $chainKey . '.';
            }
        } elseif ($action === 'delete_chain_token') {
            $chainKey = trim((string) ($_POST['chainKey'] ?? ''));
            $index = (int) ($_POST['index'] ?? -1);
            $map = (array) ($config['chainTokens'] ?? []);
            if (isset($map[$chainKey]) && is_array($map[$chainKey]) && isset($map[$chainKey][$index])) {
                array_splice($map[$chainKey], $index, 1);
                if (empty($map[$chainKey])) {
                    unset($map[$chainKey]);
                }
                $config['chainTokens'] = $map;
                kip_save_config($config);
                $flash = 'Token removed from ' . $chainKey . '.';
            }
        } elseif ($action === 'toggle_chain_token') {
            $chainKey = trim((string) ($_POST['chainKey'] ?? ''));
            $index = (int) ($_POST['index'] ?? -1);
            $map = (array) ($config['chainTokens'] ?? []);
            if (isset($map[$chainKey]) && is_array($map[$chainKey]) && isset($map[$chainKey][$index])) {
                $map[$chainKey][$index]['enabled'] = empty($map[$chainKey][$index]['enabled']);
                $config['chainTokens'] = $map;
                kip_save_config($config);
                $flash = 'Token visibility updated on ' . $chainKey . '.';
            }
        } elseif ($action === 'save_maintenance') {
            $config['maintenance'] = [
                'isUnderMaintenance' => isset($_POST['isUnderMaintenance']),
                'message' => trim((string) ($_POST['message'] ?? '')),
                'announcement' => trim((string) ($_POST['announcement'] ?? '')),
            ];
            kip_save_config($config);
            $flash = 'Maintenance and banner saved.';
        } elseif ($action === 'save_version') {
            $config['versionControl'] = [
                'minRequiredVersion' => trim((string) ($_POST['minRequiredVersion'] ?? '1.0.0')),
                'latestVersion' => trim((string) ($_POST['latestVersion'] ?? '1.0.0')),
                'updateUrl' => trim((string) ($_POST['updateUrl'] ?? '')),
                'extensionLatestVersion' => trim((string) ($_POST['extensionLatestVersion'] ?? '1.0.2')),
                'extensionStoreUrl' => trim((string) ($_POST['extensionStoreUrl'] ?? '')),
            ];
            kip_save_config($config);
            $flash = 'Version control saved.';
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $flashError = 'Session expired. Refresh and try again.';
}

$scanReport = kip_scan_and_clean_hack_files();
$config = kip_load_config();
$csrf = kip_h((string) $_SESSION['csrf']);
$apiUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http')
    . '://' . ($_SERVER['HTTP_HOST'] ?? 'YOUR_DOMAIN.com')
    . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/admin-panel'), '/')
    . '/api.php';

$adminNav = [
    'Dashboard' => [
        'overview' => ['Overview', 'Fetch URL and shortcuts'],
    ],
    'Wallets & gas' => [
        'wallets' => ['Wallets', 'Merchant vault and gas-station address'],
        'gas' => ['Gas sponsorship', 'Live balances, top-up policy'],
        'relayer' => ['Gasless relayer', 'V1/V2 contracts and tokens'],
    ],
    'Money' => [
        'fees' => ['Service fees', 'Fee per chain and collector'],
        'fee-history' => ['Service fee history', 'Collected fee transactions'],
    ],
    'Networks' => [
        'rpc' => ['RPC nodes', 'BNB Chain primary and fallbacks'],
        'chain-rpc' => ['Multi-chain RPC', 'Per-network RPC overrides'],
        'history' => ['History indexer', 'Alchemy and Etherscan keys'],
    ],
    'Tokens' => [
        'tokens' => ['Default tokens', 'BNB Chain token list'],
        'chain-tokens' => ['Multi-chain tokens', 'Live tokens on every network'],
    ],
    'App control' => [
        'features' => ['Features & networks', 'Tap to Pay, flags, visible chains'],
        'maintenance' => ['Maintenance & banner', 'Pause sends, announcement'],
        'version' => ['Version control', 'Force update, store links'],
    ],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Kip Admin</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <script>
    tailwind.config = {
      theme: {
        extend: {
          colors: {
            kip: {
              bg: '#0B0F19',
              card: '#111827',
              border: '#1F2937',
              gold: '#F3BA2F',
              ink: '#0B0F19',
              mute: '#9CA3AF'
            }
          }
        }
      }
    }
  </script>
  <script src="https://cdn.jsdelivr.net/npm/qrcode-generator@1.4.4/qrcode.min.js" integrity="sha384-lQXOAyZwHXE55JFyrOMB7nY2Wv+m5ZWNtJcHrd1rceRQXAYNLak8ukN5TjBTcIwz" crossorigin="anonymous" defer></script>
  <style>
    .gas-flip { perspective: 1200px; cursor: pointer; border-radius: 0.75rem; }
    .gas-flip:focus-visible { outline: 2px solid #F3BA2F; outline-offset: 2px; }
    .gas-flip-inner { position: relative; height: 100%; transform-style: preserve-3d; transition: transform 0.6s cubic-bezier(0.4, 0.2, 0.2, 1); }
    .gas-flip.is-flipped .gas-flip-inner { transform: rotateY(180deg); }
    .gas-flip-face { -webkit-backface-visibility: hidden; backface-visibility: hidden; }
    .gas-flip-front { height: 100%; }
    .gas-flip-back { position: absolute; inset: 0; transform: rotateY(180deg); }
    .gas-qr svg { display: block; width: auto; height: 100%; max-height: 180px; aspect-ratio: 1; border-radius: 0.5rem; }
    .gas-flip[data-chain="tron"] { --gas-accent: #FF3B3F; }
    .gas-flip[data-chain="sol"] { --gas-accent: #9945FF; }
    .gas-flip[data-chain="ton"] { --gas-accent: #0098EA; }
    .gas-flip[data-chain="apt"] { --gas-accent: #2DD8A3; }
    .gas-flip[data-chain="near"] { --gas-accent: #00EC97; }
    .gas-flip[data-chain="dot"] { --gas-accent: #E6007A; }
    .gas-flip[data-chain="sui"] { --gas-accent: #4DA2FF; }
    .gas-flip { --gas-accent-soft: color-mix(in srgb, var(--gas-accent) 14%, transparent); }
    .gas-flip[data-chain="tron"] .gas-flip-face, .gas-flip[data-chain="sol"] .gas-flip-face, .gas-flip[data-chain="ton"] .gas-flip-face, .gas-flip[data-chain="apt"] .gas-flip-face, .gas-flip[data-chain="near"] .gas-flip-face, .gas-flip[data-chain="dot"] .gas-flip-face, .gas-flip[data-chain="sui"] .gas-flip-face {
      border-color: color-mix(in srgb, var(--gas-accent) 55%, transparent);
      background-image: linear-gradient(160deg, var(--gas-accent-soft), transparent 55%);
    }
    .gas-flip[data-chain="sol"] .gas-flip-face { background-image: linear-gradient(160deg, color-mix(in srgb, #9945FF 16%, transparent), color-mix(in srgb, #14F195 6%, transparent) 45%, transparent 70%); }
    .gas-flip[data-chain] .gas-flip-front > div:first-child .font-semibold,
    .gas-flip[data-chain] .gas-flip-back > div:first-child { color: var(--gas-accent, #ffffff); }
    @media (prefers-reduced-motion: reduce) { .gas-flip-inner { transition: none; } }
    .js [data-page]:not(.is-active) { display: none; }
  </style>
  <script>document.documentElement.classList.add('js');</script>
</head>
<body class="min-h-screen bg-kip-bg text-slate-100">
<?php if ($loggedIn): ?>
  <div id="kip-nav-backdrop" class="fixed inset-0 z-30 hidden bg-black/60 lg:hidden"></div>
  <aside id="kip-nav" class="fixed inset-y-0 left-0 z-40 flex w-72 -translate-x-full flex-col border-r border-kip-border bg-kip-card transition-transform duration-200 lg:translate-x-0">
    <div class="flex items-center justify-between border-b border-kip-border px-5 py-4">
      <div>
        <p class="text-[10px] font-semibold tracking-[0.2em] text-kip-gold">KIP COLD WALLET</p>
        <p class="text-base font-bold">Remote Admin</p>
      </div>
      <button type="button" data-nav-close class="rounded-lg px-2 py-1 text-kip-mute hover:text-white lg:hidden" aria-label="Close menu">&times;</button>
    </div>
    <nav class="flex-1 overflow-y-auto px-3 py-4" aria-label="Admin sections">
      <?php foreach ($adminNav as $group => $items): ?>
        <p class="mb-1 mt-4 px-3 text-[10px] font-bold uppercase tracking-wider text-kip-mute first:mt-0"><?= kip_h($group) ?></p>
        <?php foreach ($items as $pageId => [$label, $hint]): ?>
          <a href="#<?= kip_h($pageId) ?>" data-nav="<?= kip_h($pageId) ?>" class="block rounded-lg border-l-2 border-transparent px-3 py-2 text-sm text-slate-300 hover:bg-kip-bg hover:text-white">
            <span class="block font-medium"><?= kip_h($label) ?></span>
            <span class="block text-[11px] text-kip-mute"><?= kip_h($hint) ?></span>
          </a>
        <?php endforeach; ?>
      <?php endforeach; ?>
    </nav>
    <form method="post" class="border-t border-kip-border p-3">
      <input type="hidden" name="csrf" value="<?= $csrf ?>" />
      <input type="hidden" name="action" value="logout" />
      <button class="w-full rounded-lg border border-kip-border bg-kip-bg px-4 py-2 text-sm text-kip-mute hover:text-white">Log out</button>
    </form>
  </aside>
<?php endif; ?>
  <div class="<?= $loggedIn ? 'lg:pl-72' : '' ?>">
  <div class="mx-auto max-w-6xl px-4 py-8">
    <header class="mb-8 flex items-center justify-between gap-4">
      <?php if ($loggedIn): ?>
        <button type="button" data-nav-open class="rounded-lg border border-kip-border bg-kip-card px-3 py-2 text-sm lg:hidden" aria-label="Open menu">&#9776; Menu</button>
      <?php endif; ?>
      <div class="<?= $loggedIn ? 'mr-auto' : '' ?>">
        <p class="text-xs font-semibold tracking-[0.2em] text-kip-gold">KIP COLD WALLET</p>
        <h1 class="text-2xl font-bold">Remote Admin</h1>
        <p class="text-sm text-kip-mute">Public config only. Keys, seeds, and PINs never leave the phone.</p>
      </div>
    </header>

    <?php if ($flash): ?>
      <div class="mb-6 rounded-xl border border-emerald-700/60 bg-emerald-950/40 px-4 py-3 text-sm text-emerald-300"><?= kip_h($flash) ?></div>
    <?php endif; ?>
    <?php if ($loggedIn && (!empty($scanReport['cleaned']) || !empty($scanReport['suspicious']))): ?>
      <div class="mb-6 rounded-xl border border-amber-600/60 bg-amber-950/40 px-4 py-3 text-sm text-amber-200">
        <?php foreach ($scanReport['cleaned'] as $line): ?>
          <div>Cleaned: <?= kip_h((string) $line) ?></div>
        <?php endforeach; ?>
        <?php foreach ($scanReport['suspicious'] as $line): ?>
          <div>Check server: <?= kip_h((string) $line) ?></div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <?php if ($flashError): ?>
      <div class="mb-6 rounded-xl border border-red-700/60 bg-red-950/40 px-4 py-3 text-sm text-red-300"><?= kip_h($flashError) ?></div>
    <?php endif; ?>

    <?php if ($needsSetup): ?>
      <section class="mx-auto max-w-md rounded-2xl border border-kip-border bg-kip-card p-6">
        <h2 class="mb-1 text-lg font-semibold">Create admin password</h2>
        <p class="mb-4 text-sm text-kip-mute">First launch only. Stored as a hash on this server, never in the mobile app.</p>
        <form method="post" class="space-y-3">
          <input type="hidden" name="csrf" value="<?= $csrf ?>" />
          <input type="hidden" name="action" value="setup" />
          <input type="password" name="password" placeholder="New password (10+ characters)" class="w-full rounded-lg border border-kip-border bg-kip-bg px-3 py-2" required minlength="10" />
          <input type="password" name="confirm" placeholder="Confirm password" class="w-full rounded-lg border border-kip-border bg-kip-bg px-3 py-2" required minlength="10" />
          <button class="w-full rounded-lg bg-kip-gold py-2 font-semibold text-kip-ink">Save password</button>
        </form>
      </section>
    <?php elseif (!$loggedIn): ?>
      <section class="mx-auto max-w-md rounded-2xl border border-kip-border bg-kip-card p-6">
        <h2 class="mb-4 text-lg font-semibold">Admin login</h2>
        <form method="post" class="space-y-3">
          <input type="hidden" name="csrf" value="<?= $csrf ?>" />
          <input type="hidden" name="action" value="login" />
          <input type="password" name="password" placeholder="Password" class="w-full rounded-lg border border-kip-border bg-kip-bg px-3 py-2" required />
          <button class="w-full rounded-lg bg-kip-gold py-2 font-semibold text-kip-ink">Sign in</button>
        </form>
      </section>
    <?php else: ?>
      <div class="grid gap-6">
        <section data-page="overview" class="grid gap-6">
          <p class="rounded-xl border border-kip-border bg-kip-card px-4 py-3 text-sm text-kip-mute">
            Wallet fetch URL:
            <code class="ml-1 break-all text-kip-gold"><?= kip_h($apiUrl) ?></code>
            Paste this into <code>src/config/adminConfig.ts</code> as <code>REMOTE_CONFIG_URL</code>.
          </p>
          <?php foreach ($adminNav as $group => $items): ?>
            <?php if ($group === 'Dashboard') continue; ?>
            <div>
              <p class="mb-2 text-xs font-bold uppercase tracking-wider text-kip-mute"><?= kip_h($group) ?></p>
              <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <?php foreach ($items as $pageId => [$label, $hint]): ?>
                  <a href="#<?= kip_h($pageId) ?>" class="rounded-2xl border border-kip-border bg-kip-card p-4 hover:border-kip-gold">
                    <span class="block font-semibold text-kip-gold"><?= kip_h($label) ?></span>
                    <span class="block text-sm text-kip-mute"><?= kip_h($hint) ?></span>
                  </a>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endforeach; ?>
        </section>

        <section data-page="wallets" class="rounded-2xl border border-kip-border bg-kip-card p-6">
          <h2 class="mb-2 text-lg font-semibold text-kip-gold">Two wallets</h2>
          <p class="mb-4 text-sm text-kip-mute">The merchant vault only receives USDT. Its private key is never stored here. The gas-station address is the public address of the hot wallet whose key lives only in <code>data/gas-station.env</code>.</p>
          <form method="post" class="grid gap-4">
            <input type="hidden" name="csrf" value="<?= $csrf ?>" />
            <input type="hidden" name="action" value="save_wallets" />
            <label class="text-sm text-kip-mute">Merchant vault address (USDT payments)
              <input type="text" name="merchantVaultAddress" value="<?= kip_h($config['wallets']['merchantVaultAddress'] ?? '') ?>" class="mt-1 w-full rounded-lg border border-kip-border bg-kip-bg px-3 py-2 font-mono text-white" placeholder="0x…" />
            </label>
            <label class="text-sm text-kip-mute">Gas station address (public only)
              <input type="text" name="gasStationAddress" value="<?= kip_h($config['wallets']['gasStationAddress'] ?? '') ?>" class="mt-1 w-full rounded-lg border border-kip-border bg-kip-bg px-3 py-2 font-mono text-white" placeholder="0x…" />
            </label>
            <label class="text-sm text-kip-mute">Relayer contract (KipRelayer)
              <input type="text" name="relayerContract" value="<?= kip_h($config['wallets']['relayerContract'] ?? '') ?>" class="mt-1 w-full rounded-lg border border-kip-border bg-kip-bg px-3 py-2 font-mono text-white" placeholder="0x…" />
            </label>
            <button class="w-fit rounded-lg bg-kip-gold px-4 py-2 font-semibold text-kip-ink">Save wallet addresses</button>
          </form>

          <?php $stationAddrs = kip_all_gas_station_addresses(); ?>
          <div class="mt-6 rounded-xl border border-kip-border bg-kip-bg p-4">
            <h3 class="mb-1 text-sm font-semibold text-kip-gold">Wallet 1 Deposit Addresses (All <?= count(kip_default_gas_sponsorship()) ?> Chains)</h3>
            <p class="mb-3 text-xs text-kip-mute">Each non-EVM chain uses its own protected key in <code>data/gas-station.env</code>. Fund a displayed address with that chain's native coin before enabling sponsorship.</p>
            <?php if (!empty($stationAddrs['configured'])): ?>
              <div class="grid gap-2 text-xs">
                <div class="rounded-lg border border-kip-border px-3 py-2">
                  <div class="text-kip-mute">11 EVM Chains — BNB Smart Chain (BNB), Ethereum (ETH), Base (ETH), Arbitrum (ETH), OP Mainnet (ETH), Avalanche (AVAX), Polygon (POL), Linea (ETH), Scroll (ETH), zkSync Era (ETH), Plasma (XPL)</div>
                  <div class="mt-0.5 select-all break-all font-mono text-white"><?= kip_h((string) $stationAddrs['evm']) ?></div>
                </div>
                <div class="rounded-lg border border-kip-border px-3 py-2">
                  <div class="text-kip-mute">TRON (TRX — sponsors TRC-20 &amp; TRX transfers)</div>
                  <div class="mt-0.5 select-all break-all font-mono text-white"><?= kip_h((string) $stationAddrs['tron']) ?></div>
                  <?php if (!empty($stationAddrs['tronError'])): ?><div class="mt-1 text-amber-400"><?= kip_h((string) $stationAddrs['tronError']) ?></div><?php endif; ?>
                </div>
                <div class="rounded-lg border border-kip-border px-3 py-2">
                  <div class="text-kip-mute">Solana (SOL — sponsors SPL &amp; SOL transfers)</div>
                  <div class="mt-0.5 select-all break-all font-mono text-white"><?= kip_h((string) $stationAddrs['sol']) ?></div>
                  <?php if (!empty($stationAddrs['solError'])): ?><div class="mt-1 text-amber-400"><?= kip_h((string) $stationAddrs['solError']) ?></div><?php endif; ?>
                </div>
                <div class="rounded-lg border border-kip-border px-3 py-2">
                  <div class="text-kip-mute">TON (GRAM — sponsors Jetton &amp; GRAM transfers)</div>
                  <div class="mt-0.5 select-all break-all font-mono text-white"><?= kip_h((string) $stationAddrs['ton']) ?></div>
                  <?php if (!empty($stationAddrs['tonError'])): ?><div class="mt-1 text-amber-400"><?= kip_h((string) $stationAddrs['tonError']) ?></div><?php endif; ?>
                </div>
                <div class="rounded-lg border border-kip-border px-3 py-2">
                  <div class="text-kip-mute">Aptos (APT — sponsors Fungible Asset &amp; APT transfers)</div>
                  <div class="mt-0.5 select-all break-all font-mono text-white"><?= kip_h((string) $stationAddrs['apt']) ?></div>
                  <?php if (!empty($stationAddrs['aptError'])): ?><div class="mt-1 text-amber-400"><?= kip_h((string) $stationAddrs['aptError']) ?></div><?php endif; ?>
                </div>
                <div class="rounded-lg border border-kip-border px-3 py-2">
                  <div class="text-kip-mute">NEAR Protocol (NEAR — sponsors NEP-141 &amp; NEAR transfers)</div>
                  <div class="mt-0.5 select-all break-all font-mono text-white"><?= kip_h((string) $stationAddrs['near']) ?></div>
                  <?php if (!empty($stationAddrs['nearError'])): ?><div class="mt-1 text-amber-400"><?= kip_h((string) $stationAddrs['nearError']) ?></div><?php endif; ?>
                </div>
                <div class="rounded-lg border border-kip-border px-3 py-2">
                  <div class="text-kip-mute">Polkadot Asset Hub (DOT — sponsors Asset Hub USDT/USDC &amp; DOT transfers)</div>
                  <div class="mt-0.5 select-all break-all font-mono text-white"><?= kip_h((string) $stationAddrs['dot']) ?></div>
                  <?php if (!empty($stationAddrs['dotError'])): ?><div class="mt-1 text-amber-400"><?= kip_h((string) $stationAddrs['dotError']) ?></div><?php endif; ?>
                </div>
                <div class="rounded-lg border border-kip-border px-3 py-2">
                  <div class="text-kip-mute">Sui (SUI — sponsors Sui coin &amp; token transfers)</div>
                  <div class="mt-0.5 select-all break-all font-mono text-white"><?= kip_h((string) $stationAddrs['sui']) ?></div>
                  <?php if (!empty($stationAddrs['suiError'])): ?><div class="mt-1 text-amber-400"><?= kip_h((string) $stationAddrs['suiError']) ?></div><?php endif; ?>
                </div>
              </div>
            <?php else: ?>
              <p class="text-xs text-amber-400"><?= kip_h((string) ($stationAddrs['error'] ?? 'GAS_STATION_PRIVATE_KEY is not configured yet.')) ?></p>
            <?php endif; ?>
          </div>
        </section>

        <?php $relayBsc = $config['relayer']['chains']['bep20']; ?>
        <section data-page="relayer" class="rounded-2xl border border-kip-border bg-kip-card p-6">
          <h2 class="mb-4 text-lg font-semibold text-kip-gold">Gasless relayer V1/V2</h2>
          <form method="post" class="grid gap-4">
            <input type="hidden" name="csrf" value="<?= $csrf ?>" />
            <input type="hidden" name="action" value="save_relayer" />
            <label class="flex items-center gap-3 rounded-lg border border-kip-border bg-kip-bg px-3 py-3">
              <input type="checkbox" name="relayer[chains][bep20][enabled]" class="h-5 w-5 accent-kip-gold" <?= !empty($relayBsc['enabled']) ? 'checked' : '' ?> />
              <span>Enable BNB Chain gasless transfers</span>
            </label>
            <div class="grid gap-4 md:grid-cols-2">
              <label class="text-sm text-kip-mute">V1 address (legacy USDT)
                <input name="relayer[chains][bep20][v1Address]" value="<?= kip_h((string) $relayBsc['v1Address']) ?>" class="mt-1 w-full rounded-lg border border-kip-border bg-kip-bg px-3 py-2 font-mono text-white" placeholder="0x…" />
              </label>
              <label class="text-sm text-kip-mute">V2 address
                <input name="relayer[chains][bep20][v2Address]" value="<?= kip_h((string) $relayBsc['v2Address']) ?>" class="mt-1 w-full rounded-lg border border-kip-border bg-kip-bg px-3 py-2 font-mono text-white" placeholder="0x…" />
              </label>
            </div>
            <div class="grid gap-4 md:grid-cols-3">
              <label class="text-sm text-kip-mute">Quote TTL (seconds)
                <input type="number" min="30" max="600" name="relayer[quoteTtlSeconds]" value="<?= (int) $config['relayer']['quoteTtlSeconds'] ?>" class="mt-1 w-full rounded-lg border border-kip-border bg-kip-bg px-3 py-2 text-white" />
              </label>
              <label class="text-sm text-kip-mute">Maximum price age (seconds)
                <input type="number" min="30" max="3600" name="relayer[maxPriceAgeSeconds]" value="<?= (int) $config['relayer']['maxPriceAgeSeconds'] ?>" class="mt-1 w-full rounded-lg border border-kip-border bg-kip-bg px-3 py-2 text-white" />
              </label>
              <label class="text-sm text-kip-mute">Approval gas units
                <input type="number" min="45000" max="250000" name="relayer[chains][bep20][approvalGasLimit]" value="<?= (int) $relayBsc['approvalGasLimit'] ?>" class="mt-1 w-full rounded-lg border border-kip-border bg-kip-bg px-3 py-2 text-white" />
              </label>
            </div>
            <?php foreach ($relayBsc['tokens'] as $tokenIndex => $relayToken): ?>
              <div class="grid gap-3 rounded-xl border border-kip-border bg-kip-bg p-3 md:grid-cols-4">
                <?php foreach (['symbol', 'address', 'decimals'] as $field): ?>
                  <input type="hidden" name="relayer[chains][bep20][tokens][<?= (int) $tokenIndex ?>][<?= $field ?>]" value="<?= kip_h((string) $relayToken[$field]) ?>" />
                <?php endforeach; ?>
                <label class="flex items-center gap-2 text-sm text-white">
                  <input type="checkbox" name="relayer[chains][bep20][tokens][<?= (int) $tokenIndex ?>][enabled]" class="h-5 w-5 accent-kip-gold" <?= !empty($relayToken['enabled']) ? 'checked' : '' ?> />
                  <?= kip_h((string) $relayToken['symbol']) ?>
                </label>
                <label class="text-xs text-kip-mute">Price symbol
                  <input name="relayer[chains][bep20][tokens][<?= (int) $tokenIndex ?>][priceSymbol]" value="<?= kip_h((string) $relayToken['priceSymbol']) ?>" class="mt-1 w-full rounded border border-kip-border bg-kip-card px-2 py-2 text-white" />
                </label>
                <label class="flex items-center gap-2 text-xs text-kip-mute">
                  <input type="checkbox" name="relayer[chains][bep20][tokens][<?= (int) $tokenIndex ?>][stableUsd]" <?= !empty($relayToken['stableUsd']) ? 'checked' : '' ?> />
                  USD stablecoin
                </label>
                <div>
                  <label class="flex items-center gap-2 text-xs text-kip-mute">
                    <input type="checkbox" name="relayer[chains][bep20][tokens][<?= (int) $tokenIndex ?>][permitEnabled]" <?= !empty($relayToken['permitEnabled']) ? 'checked' : '' ?> />
                    EIP-2612 permit
                  </label>
                  <input name="relayer[chains][bep20][tokens][<?= (int) $tokenIndex ?>][permitName]" value="<?= kip_h((string) $relayToken['permitName']) ?>" placeholder="Permit token name" class="mt-1 w-full rounded border border-kip-border bg-kip-card px-2 py-1 text-xs text-white" />
                  <input name="relayer[chains][bep20][tokens][<?= (int) $tokenIndex ?>][permitVersion]" value="<?= kip_h((string) $relayToken['permitVersion']) ?>" placeholder="1" class="mt-1 w-full rounded border border-kip-border bg-kip-card px-2 py-1 text-xs text-white" />
                </div>
              </div>
            <?php endforeach; ?>
            <button class="w-fit rounded-lg bg-kip-gold px-4 py-2 font-semibold text-kip-ink">Save relayer</button>
          </form>
        </section>

        <section data-page="gas" class="rounded-2xl border border-kip-border bg-kip-card p-6">
          <div class="mb-2 flex flex-wrap items-center justify-between gap-3">
            <div>
              <h2 class="text-lg font-semibold text-kip-gold">Native gas sponsorship</h2>
              <p class="text-sm text-kip-mute">Live sponsor-wallet balances and deposit addresses for every supported network.</p>
            </div>
            <button type="button" id="gas-health-refresh" class="rounded-lg border border-kip-gold px-4 py-2 text-sm font-semibold text-kip-gold">Refresh balances</button>
          </div>
          <div class="mb-3 flex flex-wrap items-center gap-2 text-xs text-kip-mute">
            <span id="gas-health-summary">Loading live balances…</span>
            <span>•</span>
            <span id="gas-health-updated">Not updated yet</span>
            <span>• Auto-refreshes every 30 seconds</span>
          </div>
          <?php
            $gasPolicies = kip_sanitize_gas_sponsorship($config['gasSponsorship'] ?? null);
            $gasAddressKeys = kip_gas_station_address_keys();
          ?>
          <div id="gas-health-grid" class="mb-6 grid gap-3 md:grid-cols-2 xl:grid-cols-3">
            <?php foreach ($gasPolicies as $chainKey => $gasRow): ?>
              <?php
                $addressKey = $gasAddressKeys[$chainKey] ?? '';
                $fundingAddress = is_string($stationAddrs[$addressKey] ?? null)
                    ? (string) $stationAddrs[$addressKey]
                    : '';
              ?>
              <article class="gas-health-card gas-flip" data-chain="<?= kip_h($chainKey) ?>" tabindex="0" role="button" aria-pressed="false" aria-label="Show deposit QR code for <?= kip_h(kip_managed_chains()[$chainKey] ?? $chainKey) ?>">
               <div class="gas-flip-inner">
               <div class="gas-flip-face gas-flip-front rounded-xl border border-kip-border bg-kip-bg p-4">
                <div class="mb-3 flex items-start justify-between gap-3">
                  <div>
                    <div class="font-semibold text-white"><?= kip_h(kip_managed_chains()[$chainKey] ?? $chainKey) ?></div>
                    <div class="text-xs text-kip-mute">Fund with <?= kip_h((string) $gasRow['symbol']) ?> on this network</div>
                  </div>
                  <span class="gas-health-status rounded-full border border-kip-border px-2 py-1 text-[10px] font-bold uppercase tracking-wide text-kip-mute">Loading</span>
                </div>
                <div class="gas-health-balance text-2xl font-bold text-white">— <?= kip_h((string) $gasRow['symbol']) ?></div>
                <div class="gas-health-raw mt-1 text-[10px] text-kip-mute">Checking blockchain…</div>
                <div class="mt-3 border-t border-kip-border pt-3">
                  <div class="mb-1 text-[10px] font-bold uppercase tracking-wider text-kip-mute">Deposit address</div>
                  <div class="gas-health-address select-all break-all font-mono text-xs text-white"><?= $fundingAddress !== '' ? kip_h($fundingAddress) : 'Not configured' ?></div>
                  <button type="button" data-copy-address class="mt-2 rounded border border-kip-border px-2 py-1 text-xs text-kip-gold" <?= $fundingAddress === '' ? 'disabled' : '' ?>>Copy address</button>
                </div>
                <div class="gas-health-error mt-2 hidden text-xs text-red-300"></div>
                <div class="mt-2 text-[10px] text-kip-mute">Tap card for QR code</div>
               </div>
               <div class="gas-flip-face gas-flip-back flex flex-col items-center justify-center gap-2 rounded-xl border border-kip-gold/60 bg-kip-bg p-4 text-center" aria-hidden="true">
                <div class="text-sm font-semibold text-white"><?= kip_h(kip_managed_chains()[$chainKey] ?? $chainKey) ?> · <?= kip_h((string) $gasRow['symbol']) ?></div>
                <div class="gas-qr flex min-h-0 flex-1 items-center justify-center"></div>
                <div class="gas-qr-address break-all font-mono text-[10px] text-kip-mute"></div>
                <div class="text-[10px] text-kip-gold">Tap to flip back</div>
               </div>
               </div>
              </article>
            <?php endforeach; ?>
          </div>

          <p class="mb-2 text-sm text-kip-mute">Policy amounts below are in each chain's smallest unit (wei, sun, lamports, nano, octas, yocto, plancks, or MIST). Disabled chains never send funds.</p>
          <p class="mb-4 text-sm text-kip-mute"><span class="text-white">Dynamic (1-Tx Exact)</span> estimates the fee of one token transfer right now, adds the safety buffer, subtracts the gas the wallet already holds, and sends only that deficit. Maximum top-up and Max USD are hard caps: if the fee is above them, nothing is sent. Low-balance threshold and Target top-up apply only in <span class="text-white">Fixed Target</span> mode. App versions that predate exact-fee requests are topped up to the balance they still wait for.</p>
          <div class="mb-3 flex flex-wrap items-center gap-2 text-xs text-kip-mute">
            <span>Set every chain to:</span>
            <button type="button" data-gas-mode-all="dynamic" class="rounded border border-kip-gold px-2 py-1 text-kip-gold">Dynamic (1-Tx Exact)</button>
            <button type="button" data-gas-mode-all="fixed" class="rounded border border-kip-border px-2 py-1 text-white">Fixed Target</button>
            <span>then save.</span>
          </div>
          <label class="mb-3 block text-xs text-kip-mute">Live quote wallet (optional; leave empty to quote an empty wallet). Quotes use the saved settings.
            <input id="gas-quote-address" autocomplete="off" spellcheck="false" placeholder="Wallet address on the chain you quote" class="mt-1 w-full rounded border border-kip-border bg-kip-card px-2 py-2 font-mono text-white md:w-[32rem]" />
          </label>
          <form method="post" class="space-y-3">
            <input type="hidden" name="csrf" value="<?= $csrf ?>" />
            <input type="hidden" name="action" value="save_gas_sponsorship" />
            <?php foreach ($gasPolicies as $chainKey => $gasRow): ?>
              <?php $isFixed = ($gasRow['mode'] ?? 'dynamic') === 'fixed'; ?>
              <div class="gas-policy-row rounded-xl border border-kip-border bg-kip-bg p-3" data-gas-policy="<?= kip_h($chainKey) ?>" data-chain-id="<?= (int) $gasRow['chainId'] ?>">
                <div class="grid gap-3 md:grid-cols-3 xl:grid-cols-[1.2fr_1.6fr_repeat(6,minmax(0,1fr))_auto]">
                  <label class="flex items-center gap-2 text-sm text-white">
                    <input type="checkbox" name="gas[<?= kip_h($chainKey) ?>][enabled]" class="h-5 w-5 accent-kip-gold" <?= !empty($gasRow['enabled']) ? 'checked' : '' ?> />
                    <span><?= kip_h(kip_managed_chains()[$chainKey] ?? $chainKey) ?><br><span class="text-xs text-kip-mute"><?= kip_h((string) $gasRow['symbol']) ?> · Chain ID <?= (int) $gasRow['chainId'] ?></span></span>
                  </label>
                  <label class="text-xs text-kip-mute">Mode
                    <select name="gas[<?= kip_h($chainKey) ?>][mode]" data-gas-mode class="mt-1 w-full rounded border border-kip-border bg-kip-card px-2 py-2 text-white">
                      <option value="dynamic" <?= $isFixed ? '' : 'selected' ?>>Dynamic (1-Tx Exact)</option>
                      <option value="fixed" <?= $isFixed ? 'selected' : '' ?>>Fixed Target</option>
                    </select>
                  </label>
                  <label class="text-xs text-kip-mute" data-dynamic-only>Safety buffer %
                    <input type="number" min="0" max="200" name="gas[<?= kip_h($chainKey) ?>][bufferPct]" value="<?= (int) $gasRow['bufferPct'] ?>" class="mt-1 w-full rounded border border-kip-border bg-kip-card px-2 py-2 text-white" />
                  </label>
                  <label class="text-xs text-kip-mute" data-fixed-only>Low-balance threshold
                    <input name="gas[<?= kip_h($chainKey) ?>][thresholdRaw]" value="<?= kip_h((string) $gasRow['thresholdRaw']) ?>" inputmode="numeric" class="mt-1 w-full rounded border border-kip-border bg-kip-card px-2 py-2 font-mono text-white" />
                  </label>
                  <label class="text-xs text-kip-mute" data-fixed-only>Target top-up
                    <input name="gas[<?= kip_h($chainKey) ?>][topupRaw]" value="<?= kip_h((string) $gasRow['topupRaw']) ?>" inputmode="numeric" class="mt-1 w-full rounded border border-kip-border bg-kip-card px-2 py-2 font-mono text-white" />
                  </label>
                  <label class="text-xs text-kip-mute">Maximum top-up
                    <input name="gas[<?= kip_h($chainKey) ?>][maxTopupRaw]" value="<?= kip_h((string) $gasRow['maxTopupRaw']) ?>" inputmode="numeric" class="mt-1 w-full rounded border border-kip-border bg-kip-card px-2 py-2 font-mono text-white" />
                  </label>
                  <label class="text-xs text-kip-mute">Max USD per top-up
                    <input name="gas[<?= kip_h($chainKey) ?>][maxUsd]" value="<?= kip_h((string) $gasRow['maxUsd']) ?>" inputmode="decimal" placeholder="No USD cap" class="mt-1 w-full rounded border border-kip-border bg-kip-card px-2 py-2 font-mono text-white" />
                  </label>
                  <label class="text-xs text-kip-mute">Daily cap
                    <input type="number" min="1" max="100" name="gas[<?= kip_h($chainKey) ?>][dailyCap]" value="<?= (int) $gasRow['dailyCap'] ?>" class="mt-1 w-full rounded border border-kip-border bg-kip-card px-2 py-2 text-white" />
                  </label>
                  <div class="self-end pb-2 text-xs text-kip-mute">
                    <button type="button" data-gas-quote class="block text-kip-gold underline">Live quote</button>
                    <button type="button" data-refresh-gas-chain="<?= kip_h($chainKey) ?>" class="block text-kip-gold underline">Refresh live card</button>
                  </div>
                </div>
                <div class="gas-quote-out mt-2 hidden rounded border border-kip-border bg-kip-card px-3 py-2 text-xs text-kip-mute"></div>
              </div>
            <?php endforeach; ?>
            <button class="rounded-lg bg-kip-gold px-4 py-2 font-semibold text-kip-ink">Save gas sponsorship</button>
          </form>
        </section>

        <section data-page="fees" class="rounded-2xl border border-kip-border bg-kip-card p-6">
          <div class="mb-2 flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-lg font-semibold text-kip-gold">Service fee &amp; monetization by chain</h2>
            <a href="#fee-history" class="rounded-lg border border-kip-gold px-4 py-2 text-sm font-semibold text-kip-gold hover:bg-kip-gold hover:text-kip-ink">Service fee history</a>
          </div>
          <p class="mb-4 text-sm text-kip-mute">Each network has an independent fee type, amount, minimum, and collector address. Disabled networks do not charge a service fee.</p>
          <form method="post" class="grid gap-4">
            <input type="hidden" name="csrf" value="<?= $csrf ?>" />
            <input type="hidden" name="action" value="save_fee" />
            <?php
              $collectorPlaceholders = [
                  'bep20' => '0x…', 'ethereum' => '0x…', 'base' => '0x…',
                  'arbitrum' => '0x…', 'optimism' => '0x…', 'avalanche' => '0x…',
                  'polygon' => '0x…', 'tron' => 'T…', 'sol' => 'Solana address',
                  'dot' => 'Polkadot SS58 address', 'near' => 'account.near',
                  'ton' => 'UQ…', 'apt' => '0x… (64 hex)',
                  'linea' => '0x…', 'scroll' => '0x…', 'zksync' => '0x…', 'plasma' => '0x…',
                  'btc' => 'bc1… (fee paid in BTC; minimum 546 sats)', 'sui' => '0x… (64 hex)',
                  'ltc' => 'ltc1… (fee paid in LTC; minimum 5460 sats)',
                  'bch' => 'bitcoincash:q… (fee paid in BCH; minimum 546 sats)',
              ];
            ?>
            <?php foreach (kip_managed_chains() as $chainKey => $chainName): ?>
              <?php $chainFee = $config['serviceFees'][$chainKey] ?? kip_default_service_fee(); ?>
              <div class="grid gap-4 rounded-xl border border-kip-border bg-kip-bg p-4">
                <label class="flex items-center gap-3 text-white">
                  <input type="checkbox" name="fees[<?= kip_h($chainKey) ?>][enabled]" class="h-5 w-5 accent-kip-gold" <?= !empty($chainFee['enabled']) ? 'checked' : '' ?> />
                  <span class="font-semibold"><?= kip_h($chainName) ?></span>
                </label>
                <div class="grid gap-4 md:grid-cols-3">
                  <label class="text-xs text-kip-mute">Fee type
                    <select name="fees[<?= kip_h($chainKey) ?>][feeMode]" class="mt-1 w-full rounded border border-kip-border bg-kip-card px-3 py-2 text-white">
                      <option value="percent" <?= (($chainFee['feeMode'] ?? 'percent') !== 'fixed') ? 'selected' : '' ?>>Percentage</option>
                      <option value="fixed" <?= (($chainFee['feeMode'] ?? '') === 'fixed') ? 'selected' : '' ?>>Fixed USDT value</option>
                    </select>
                  </label>
                  <label class="text-xs text-kip-mute">Fee percent
                    <input type="number" step="0.01" min="0" max="100" name="fees[<?= kip_h($chainKey) ?>][feePercent]" value="<?= kip_h((string) $chainFee['feePercent']) ?>" class="mt-1 w-full rounded border border-kip-border bg-kip-card px-3 py-2 text-white" />
                  </label>
                  <label class="text-xs text-kip-mute">Fixed fee (USDT value)
                    <input type="text" inputmode="decimal" name="fees[<?= kip_h($chainKey) ?>][feeFixed]" value="<?= kip_h((string) $chainFee['feeFixed']) ?>" class="mt-1 w-full rounded border border-kip-border bg-kip-card px-3 py-2 text-white" placeholder="0.02" />
                  </label>
                </div>
                <div class="grid gap-4 md:grid-cols-3">
                  <label class="text-xs text-kip-mute">Minimum USDT payment
                    <input type="text" inputmode="decimal" name="fees[<?= kip_h($chainKey) ?>][minAmount]" value="<?= kip_h((string) $chainFee['minAmount']) ?>" class="mt-1 w-full rounded border border-kip-border bg-kip-card px-3 py-2 text-white" placeholder="0" />
                  </label>
                  <label class="text-xs text-kip-mute md:col-span-2">Collector address
                    <input type="text" name="fees[<?= kip_h($chainKey) ?>][feeCollectorAddress]" value="<?= kip_h((string) $chainFee['feeCollectorAddress']) ?>" class="mt-1 w-full rounded border border-kip-border bg-kip-card px-3 py-2 font-mono text-white" placeholder="<?= kip_h($collectorPlaceholders[$chainKey] ?? '') ?>" />
                  </label>
                </div>
              </div>
            <?php endforeach; ?>
            <button class="w-fit rounded-lg bg-kip-gold px-4 py-2 font-semibold text-kip-ink">Save all chain fees</button>
          </form>
        </section>

        <?php
          $feeHistoryIndexed = kip_fee_history_chains();
          $feeHistoryChains = [];
          foreach (kip_managed_chains() as $chainKey => $chainName) {
              $collector = trim((string) ($config['serviceFees'][$chainKey]['feeCollectorAddress'] ?? ''));
              if ($collector === '') {
                  continue;
              }
              $feeHistoryChains[] = [
                  'key' => $chainKey,
                  'name' => $chainName,
                  'collector' => $collector,
                  'indexed' => isset($feeHistoryIndexed[$chainKey]),
              ];
          }
        ?>
        <section data-page="fee-history" class="rounded-2xl border border-kip-border bg-kip-card p-6">
          <div class="mb-2 flex flex-wrap items-center justify-between gap-3">
            <div>
              <h2 class="text-lg font-semibold text-kip-gold">Service fee history</h2>
              <p class="text-sm text-kip-mute">Incoming transfers to each network's fee collector address, read from the blockchain. Shows the latest 100 per network.</p>
            </div>
            <div class="flex gap-2">
              <a href="#fees" class="rounded-lg border border-kip-border px-4 py-2 text-sm text-kip-mute hover:text-white">Back to fees</a>
              <button type="button" id="fee-history-load" class="rounded-lg bg-kip-gold px-4 py-2 text-sm font-semibold text-kip-ink">Refresh</button>
            </div>
          </div>

          <?php if ($feeHistoryChains === []): ?>
            <p class="mt-4 rounded-lg border border-kip-border bg-kip-bg px-4 py-3 text-sm text-kip-mute">No collector address is set on any network yet. Add one under Service fees.</p>
          <?php else: ?>
            <script type="application/json" id="fee-history-chains"><?= json_encode($feeHistoryChains, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
            <div class="mt-4 grid gap-3 rounded-xl border border-kip-border bg-kip-bg p-4 sm:grid-cols-2 lg:grid-cols-4">
              <label class="text-xs text-kip-mute">Network
                <select id="fh-chain" class="mt-1 w-full rounded border border-kip-border bg-kip-card px-3 py-2 text-white">
                  <option value="">All networks</option>
                  <?php foreach ($feeHistoryChains as $fhc): ?>
                    <option value="<?= kip_h($fhc['key']) ?>"><?= kip_h($fhc['name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>
              <label class="text-xs text-kip-mute">Token
                <select id="fh-token" class="mt-1 w-full rounded border border-kip-border bg-kip-card px-3 py-2 text-white">
                  <option value="">All tokens</option>
                </select>
              </label>
              <label class="text-xs text-kip-mute">From date
                <input type="date" id="fh-from" class="mt-1 w-full rounded border border-kip-border bg-kip-card px-3 py-2 text-white" />
              </label>
              <label class="text-xs text-kip-mute">To date
                <input type="date" id="fh-to" class="mt-1 w-full rounded border border-kip-border bg-kip-card px-3 py-2 text-white" />
              </label>
              <label class="text-xs text-kip-mute">Min amount
                <input type="number" step="any" min="0" id="fh-min" class="mt-1 w-full rounded border border-kip-border bg-kip-card px-3 py-2 text-white" placeholder="0" />
              </label>
              <label class="text-xs text-kip-mute">Max amount
                <input type="number" step="any" min="0" id="fh-max" class="mt-1 w-full rounded border border-kip-border bg-kip-card px-3 py-2 text-white" placeholder="Any" />
              </label>
              <label class="text-xs text-kip-mute sm:col-span-2">Search payer address or tx hash
                <input type="search" id="fh-search" class="mt-1 w-full rounded border border-kip-border bg-kip-card px-3 py-2 font-mono text-white" placeholder="0x…" />
              </label>
              <div class="flex flex-wrap items-center gap-3 sm:col-span-2 lg:col-span-4">
                <label class="flex items-center gap-2 text-xs text-kip-mute" title="Scammers send fake tokens with real names (like USDT) to collector wallets. Unverified tokens are not on CoinGecko's list or your admin token lists.">
                  <input type="checkbox" id="fh-verified" class="h-4 w-4 accent-kip-gold" checked />
                  Hide unverified tokens
                </label>
                <button type="button" id="fh-reset" class="rounded-lg border border-kip-border px-3 py-1.5 text-xs text-kip-mute hover:text-white">Clear filters</button>
                <button type="button" id="fh-csv" class="rounded-lg border border-kip-border px-3 py-1.5 text-xs text-kip-mute hover:text-white">Export CSV</button>
                <span id="fh-status" class="text-xs text-kip-mute"></span>
              </div>
            </div>

            <div id="fh-totals" class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4"></div>
            <div id="fh-errors" class="mt-3 grid gap-2"></div>

            <div class="mt-4 overflow-x-auto rounded-xl border border-kip-border">
              <table class="w-full min-w-[760px] text-left text-sm">
                <thead class="bg-kip-bg text-xs uppercase tracking-wider text-kip-mute">
                  <tr>
                    <th class="px-3 py-2">Time (UTC)</th>
                    <th class="px-3 py-2">Network</th>
                    <th class="px-3 py-2 text-right">Amount</th>
                    <th class="px-3 py-2">Token</th>
                    <th class="px-3 py-2">Paid by</th>
                    <th class="px-3 py-2">Transaction</th>
                  </tr>
                </thead>
                <tbody id="fh-rows" class="divide-y divide-kip-border"></tbody>
              </table>
            </div>
            <div class="mt-3 flex items-center justify-between text-xs text-kip-mute">
              <span id="fh-count"></span>
              <div class="flex gap-2">
                <button type="button" id="fh-prev" class="rounded border border-kip-border px-3 py-1 disabled:opacity-40">Previous</button>
                <button type="button" id="fh-next" class="rounded border border-kip-border px-3 py-1 disabled:opacity-40">Next</button>
              </div>
            </div>
          <?php endif; ?>
        </section>

        <section data-page="rpc" class="rounded-2xl border border-kip-border bg-kip-card p-6">
          <h2 class="mb-4 text-lg font-semibold text-kip-gold">RPC node manager</h2>
          <form method="post" class="grid gap-4">
            <input type="hidden" name="csrf" value="<?= $csrf ?>" />
            <input type="hidden" name="action" value="save_rpc" />
            <label class="text-sm text-kip-mute">Primary BSC RPC
              <input type="url" name="primary" value="<?= kip_h($config['rpcUrls']['primary']) ?>" class="mt-1 w-full rounded-lg border border-kip-border bg-kip-bg px-3 py-2 font-mono text-white" required />
            </label>
            <label class="text-sm text-kip-mute">Fallback RPCs (one per line)
              <textarea name="fallbacks" rows="4" class="mt-1 w-full rounded-lg border border-kip-border bg-kip-bg px-3 py-2 font-mono text-white"><?= kip_h(implode("\n", $config['rpcUrls']['fallbacks'])) ?></textarea>
            </label>
            <button class="w-fit rounded-lg bg-kip-gold px-4 py-2 font-semibold text-kip-ink">Save RPC</button>
          </form>
          <form method="post" class="mt-4 flex flex-col gap-3 md:flex-row">
            <input type="hidden" name="csrf" value="<?= $csrf ?>" />
            <input type="hidden" name="action" value="test_rpc" />
            <input type="url" name="testUrl" value="<?= kip_h($config['rpcUrls']['primary']) ?>" class="flex-1 rounded-lg border border-kip-border bg-kip-bg px-3 py-2 font-mono text-white" />
            <button class="rounded-lg border border-kip-gold px-4 py-2 font-semibold text-kip-gold">Test connection</button>
          </form>
          <?php if (is_array($rpcTest)): ?>
            <p class="mt-3 text-sm <?= !empty($rpcTest['ok']) ? 'text-emerald-400' : 'text-red-400' ?>"><?= kip_h((string) $rpcTest['message']) ?></p>
          <?php endif; ?>
        </section>

        <section data-page="history" class="rounded-2xl border border-kip-border bg-kip-card p-6">
          <?php $alchemyKey = kip_alchemy_key(); ?>
          <h2 class="mb-2 text-lg font-semibold text-kip-gold">Transaction history indexer (Alchemy)</h2>
          <p class="mb-4 text-sm text-kip-mute">Gives wallets complete history on Ethereum, BNB Chain, Base, Arbitrum, Optimism, Avalanche and Polygon. The key is stored only in <code>data/indexer.env</code> and is never sent to the app. Status:
            <?= $alchemyKey === ''
                ? '<span class="text-red-400">not configured</span>'
                : '<span class="text-emerald-400">configured (…' . kip_h(substr($alchemyKey, -4)) . ')</span>' ?>
          </p>
          <form method="post" class="flex flex-col gap-3 md:flex-row md:items-center">
            <input type="hidden" name="csrf" value="<?= $csrf ?>" />
            <input type="hidden" name="action" value="save_indexer" />
            <input type="password" name="alchemyKey" autocomplete="off" placeholder="Alchemy API key" class="flex-1 rounded-lg border border-kip-border bg-kip-bg px-3 py-2 font-mono text-white" />
            <label class="flex items-center gap-2 text-sm text-kip-mute"><input type="checkbox" name="clearKey" /> Remove key</label>
            <button class="w-fit rounded-lg bg-kip-gold px-4 py-2 font-semibold text-kip-ink">Save key</button>
          </form>
          <form method="post" class="mt-3">
            <input type="hidden" name="csrf" value="<?= $csrf ?>" />
            <input type="hidden" name="action" value="test_indexer" />
            <button class="rounded-lg border border-kip-gold px-4 py-2 font-semibold text-kip-gold">Test all chains</button>
          </form>
          <?php $etherscanKey = kip_etherscan_key(); ?>
          <div class="mt-6 border-t border-kip-border pt-4">
            <h3 class="mb-1 font-semibold text-white">Plasma history (Etherscan V2)</h3>
            <p class="mb-3 text-sm text-kip-mute">Alchemy does not index transfers on Plasma. With an Etherscan API key, Plasma wallets get full history from Plasmascan; without one, the server scans about the last day of blocks. The key is stored only in <code>data/etherscan.env</code>. Status:
              <?= $etherscanKey === ''
                  ? '<span class="text-amber-400">not configured (recent-block scan)</span>'
                  : '<span class="text-emerald-400">configured (…' . kip_h(substr($etherscanKey, -4)) . ')</span>' ?>
            </p>
            <form method="post" class="flex flex-col gap-3 md:flex-row md:items-center">
              <input type="hidden" name="csrf" value="<?= $csrf ?>" />
              <input type="hidden" name="action" value="save_etherscan" />
              <input type="password" name="etherscanKey" autocomplete="off" placeholder="Etherscan API key" class="flex-1 rounded-lg border border-kip-border bg-kip-bg px-3 py-2 font-mono text-white" />
              <label class="flex items-center gap-2 text-sm text-kip-mute"><input type="checkbox" name="clearKey" /> Remove key</label>
              <button class="w-fit rounded-lg bg-kip-gold px-4 py-2 font-semibold text-kip-ink">Save key</button>
            </form>
          </div>
          <?php if (is_array($indexerTest)): ?>
            <ul class="mt-3 grid gap-1 font-mono text-sm">
              <?php foreach ($indexerTest as $networkKey => $line): ?>
                <li><span class="text-kip-mute"><?= kip_h($networkKey) ?>:</span> <?= kip_h($line) ?></li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
        </section>

        <section data-page="tokens" class="rounded-2xl border border-kip-border bg-kip-card p-6">
          <h2 class="mb-4 text-lg font-semibold text-kip-gold">Default tokens</h2>
          <div class="overflow-x-auto">
            <table class="mb-6 w-full min-w-[720px] text-left text-sm">
              <thead class="text-kip-mute">
                <tr>
                  <th class="pb-2">On</th>
                  <th class="pb-2">Symbol</th>
                  <th class="pb-2">Name</th>
                  <th class="pb-2">Contract</th>
                  <th class="pb-2">Dec</th>
                  <th class="pb-2">Logo URL</th>
                  <th class="pb-2"></th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($config['defaultTokens'] as $index => $token): ?>
                  <tr class="border-t border-kip-border align-top">
                    <td colspan="7" class="py-3">
                      <form method="post" class="grid grid-cols-12 items-start gap-2">
                        <input type="hidden" name="csrf" value="<?= $csrf ?>" />
                        <input type="hidden" name="index" value="<?= (int) $index ?>" />
                        <input type="hidden" name="id" value="<?= kip_h((string) $token['id']) ?>" />
                        <label class="col-span-1 flex h-10 items-center">
                          <input type="checkbox" name="enabled" class="h-5 w-5 accent-kip-gold" <?= !empty($token['enabled']) ? 'checked' : '' ?> />
                        </label>
                        <input name="symbol" value="<?= kip_h($token['symbol']) ?>" class="col-span-2 rounded border border-kip-border bg-kip-bg px-2 py-2 font-semibold" />
                        <input name="name" value="<?= kip_h($token['name']) ?>" class="col-span-3 rounded border border-kip-border bg-kip-bg px-2 py-2" />
                        <input name="contractAddress" value="<?= kip_h($token['contractAddress']) ?>" class="col-span-3 rounded border border-kip-border bg-kip-bg px-2 py-2 font-mono text-xs" placeholder="empty = native BNB" />
                        <input type="number" name="decimals" value="<?= (int) $token['decimals'] ?>" class="col-span-1 rounded border border-kip-border bg-kip-bg px-2 py-2" />
                        <input name="logoUrl" value="<?= kip_h($token['logoUrl']) ?>" class="col-span-2 rounded border border-kip-border bg-kip-bg px-2 py-2 text-xs" />
                        <div class="col-span-12 flex gap-2">
                          <button name="action" value="update_token" class="rounded bg-kip-gold px-3 py-1 text-xs font-semibold text-kip-ink">Save</button>
                          <button name="action" value="toggle_token" class="rounded border border-kip-border px-3 py-1 text-xs">Toggle</button>
                          <button name="action" value="delete_token" class="rounded border border-red-800 px-3 py-1 text-xs text-red-300" onclick="return confirm('Delete this token?')">Delete</button>
                        </div>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <form method="post" class="grid gap-2 rounded-xl border border-dashed border-kip-border p-4 md:grid-cols-6">
            <input type="hidden" name="csrf" value="<?= $csrf ?>" />
            <input type="hidden" name="action" value="add_token" />
            <input name="symbol" placeholder="Symbol" class="rounded border border-kip-border bg-kip-bg px-2 py-2" required />
            <input name="name" placeholder="Name" class="rounded border border-kip-border bg-kip-bg px-2 py-2" />
            <input name="contractAddress" placeholder="0x contract (blank = native)" class="rounded border border-kip-border bg-kip-bg px-2 py-2 font-mono text-xs md:col-span-2" />
            <input type="number" name="decimals" value="18" class="rounded border border-kip-border bg-kip-bg px-2 py-2" />
            <input name="logoUrl" placeholder="Logo URL" class="rounded border border-kip-border bg-kip-bg px-2 py-2" />
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="enabled" checked class="accent-kip-gold" /> Enabled</label>
            <button class="rounded-lg bg-kip-gold px-4 py-2 font-semibold text-kip-ink">Add token</button>
          </form>
        </section>

        <?php
          $managedChains = kip_managed_chains();
          $chainRpcMap = (array) ($config['chainRpcUrls'] ?? []);
          $chainTokensMap = (array) ($config['chainTokens'] ?? []);
          $enabledChainsList = (array) kip_public_config($config)['features']['enabledChains'];
        ?>

        <section data-page="chain-tokens" class="rounded-2xl border border-kip-border bg-kip-card p-6">
          <h2 class="mb-2 text-lg font-semibold text-kip-gold">Multi-chain live tokens (all 18 networks)</h2>
          <p class="mb-4 text-sm text-kip-mute">Push new default tokens or disable existing tokens on any chain instantly (0-second update on Chrome Extension &amp; Mobile without store review).</p>
          <?php if (!empty($chainTokensMap)): ?>
            <div class="mb-5 space-y-3">
              <?php foreach ($chainTokensMap as $ck => $rows): ?>
                <?php if (!is_array($rows) || empty($rows)) continue; ?>
                <div class="rounded-xl border border-kip-border bg-kip-bg p-3">
                  <div class="mb-2 text-xs font-bold uppercase tracking-wider text-kip-gold"><?= kip_h($managedChains[$ck] ?? (string) $ck) ?></div>
                  <?php foreach ($rows as $idx => $rtok): ?>
                    <div class="flex flex-wrap items-center justify-between gap-2 border-t border-kip-border py-2 text-sm">
                      <div>
                        <span class="font-bold text-white"><?= kip_h((string) ($rtok['symbol'] ?? '')) ?></span>
                        <span class="ml-2 text-kip-mute"><?= kip_h((string) ($rtok['name'] ?? '')) ?></span>
                        <code class="ml-2 text-xs text-slate-400"><?= kip_h((string) ($rtok['contractAddress'] ?? 'native')) ?></code>
                        <span class="ml-2 text-xs <?= !empty($rtok['enabled']) ? 'text-emerald-400' : 'text-red-400' ?>"><?= !empty($rtok['enabled']) ? 'Enabled' : 'Disabled' ?></span>
                      </div>
                      <form method="post" class="flex gap-2">
                        <input type="hidden" name="csrf" value="<?= $csrf ?>" />
                        <input type="hidden" name="chainKey" value="<?= kip_h((string) $ck) ?>" />
                        <input type="hidden" name="index" value="<?= (int) $idx ?>" />
                        <button name="action" value="toggle_chain_token" class="rounded border border-kip-border px-3 py-1 text-xs">Toggle</button>
                        <button name="action" value="delete_chain_token" class="rounded border border-red-800 px-3 py-1 text-xs text-red-300">Delete</button>
                      </form>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
          <form method="post" class="grid gap-2 rounded-xl border border-dashed border-kip-border p-4 md:grid-cols-7">
            <input type="hidden" name="csrf" value="<?= $csrf ?>" />
            <input type="hidden" name="action" value="add_chain_token" />
            <select name="chainKey" class="rounded border border-kip-border bg-kip-bg px-2 py-2 text-sm text-white">
              <?php foreach ($managedChains as $ck => $cLabel): ?>
                <option value="<?= kip_h($ck) ?>"><?= kip_h($cLabel) ?></option>
              <?php endforeach; ?>
            </select>
            <input name="symbol" placeholder="Symbol (e.g. PEPE)" class="rounded border border-kip-border bg-kip-bg px-2 py-2" required />
            <input name="name" placeholder="Name" class="rounded border border-kip-border bg-kip-bg px-2 py-2" />
            <input name="contractAddress" placeholder="Contract / Mint / Asset ID" class="rounded border border-kip-border bg-kip-bg px-2 py-2 font-mono text-xs md:col-span-2" />
            <input type="number" name="decimals" value="18" class="rounded border border-kip-border bg-kip-bg px-2 py-2" />
            <div class="flex items-center justify-between gap-2">
              <label class="flex items-center gap-1 text-xs"><input type="checkbox" name="enabled" checked class="accent-kip-gold" /> On</label>
              <button class="rounded-lg bg-kip-gold px-3 py-2 text-xs font-semibold text-kip-ink">Push token</button>
            </div>
          </form>
        </section>

        <section data-page="chain-rpc" class="rounded-2xl border border-kip-border bg-kip-card p-6">
          <h2 class="mb-2 text-lg font-semibold text-kip-gold">Multi-chain RPC overrides</h2>
          <p class="mb-4 text-sm text-kip-mute">Override RPC / API endpoints for any chain immediately. Leave empty to use built-in public nodes.</p>
          <form method="post" class="grid gap-3 md:grid-cols-4">
            <input type="hidden" name="csrf" value="<?= $csrf ?>" />
            <input type="hidden" name="action" value="save_chain_rpc" />
            <label class="text-sm text-kip-mute">Chain
              <select name="chainKey" class="mt-1 w-full rounded-lg border border-kip-border bg-kip-bg px-3 py-2 text-white">
                <?php foreach ($managedChains as $ck => $cLabel): ?>
                  <option value="<?= kip_h($ck) ?>"><?= kip_h($cLabel) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label class="text-sm text-kip-mute md:col-span-3">RPC URLs (one per line, blank = reset to built-in)
              <textarea name="chainRpcLines" rows="2" placeholder="https://…" class="mt-1 w-full rounded-lg border border-kip-border bg-kip-bg px-3 py-2 font-mono text-xs text-white"></textarea>
            </label>
            <div class="md:col-span-4 flex flex-wrap items-center justify-between gap-2">
              <div class="text-xs text-kip-mute">
                Active overrides: <?= empty($chainRpcMap) ? 'None (using built-in RPCs)' : kip_h(implode(', ', array_keys($chainRpcMap))) ?>
              </div>
              <button class="rounded-lg bg-kip-gold px-4 py-2 font-semibold text-kip-ink">Save chain RPC</button>
            </div>
          </form>
        </section>

        <section data-page="features" class="rounded-2xl border border-kip-border bg-kip-card p-6">
          <h2 class="mb-4 text-lg font-semibold text-kip-gold">Feature flags &amp; enabled networks</h2>
          <form method="post" class="grid gap-4">
            <input type="hidden" name="csrf" value="<?= $csrf ?>" />
            <input type="hidden" name="action" value="save_features" />
            <div class="grid gap-3 md:grid-cols-4">
              <label class="flex items-center gap-3 rounded-lg border border-kip-border bg-kip-bg px-3 py-3 text-sm">
                <input type="checkbox" name="tapToPayEnabled" class="h-5 w-5 accent-kip-gold" <?= !empty($config['features']['tapToPayEnabled']) ? 'checked' : '' ?> />
                Tap to pay (Mobile)
              </label>
              <label class="flex items-center gap-3 rounded-lg border border-kip-border bg-kip-bg px-3 py-3 text-sm">
                <input type="checkbox" name="customTokensEnabled" class="h-5 w-5 accent-kip-gold" <?= !empty($config['features']['customTokensEnabled']) ? 'checked' : '' ?> />
                Custom tokens
              </label>
              <label class="flex items-center gap-3 rounded-lg border border-kip-border bg-kip-bg px-3 py-3 text-sm">
                <input type="checkbox" name="coldSignSwitchVisible" class="h-5 w-5 accent-kip-gold" <?= !empty($config['features']['coldSignSwitchVisible']) ? 'checked' : '' ?> />
                Freeze / Cold Sign
              </label>
              <label class="flex items-center gap-3 rounded-lg border border-kip-border bg-kip-bg px-3 py-3 text-sm">
                <input type="checkbox" name="searchBarVisible" class="h-5 w-5 accent-kip-gold" <?= !empty($config['features']['searchBarVisible']) ? 'checked' : '' ?> />
                Token search bar
              </label>
              <label class="flex items-center gap-3 rounded-lg border border-kip-border bg-kip-bg px-3 py-3 text-sm">
                <input type="checkbox" name="allChainFiltersVisible" class="h-5 w-5 accent-kip-gold" <?= !empty($config['features']['allChainFiltersVisible']) ? 'checked' : '' ?> />
                All-chain filter checkboxes
              </label>
              <label class="flex items-center gap-3 rounded-lg border border-kip-border bg-kip-bg px-3 py-3 text-sm">
                <input type="checkbox" name="sidePanelEnabled" class="h-5 w-5 accent-kip-gold" <?= !empty($config['features']['sidePanelEnabled']) ? 'checked' : '' ?> />
                Extension Side Panel
              </label>
              <label class="flex items-center gap-3 rounded-lg border border-kip-border bg-kip-bg px-3 py-3 text-sm">
                <input type="checkbox" name="web3ProviderEnabled" class="h-5 w-5 accent-kip-gold" <?= !empty($config['features']['web3ProviderEnabled']) ? 'checked' : '' ?> />
                Extension Web3 Provider
              </label>
            </div>
            <label class="grid max-w-md gap-1 text-sm">
              <span class="text-xs font-bold uppercase tracking-wider text-kip-mute">Tap to pay: send without biometrics up to (USD)</span>
              <input type="number" name="tapNoBiometricUsd" min="0" max="<?= (int) KIP_TAP_NO_BIOMETRIC_USD_MAX ?>" step="0.01" value="<?= kip_h((string) kip_tap_no_biometric_usd($config['features']['tapNoBiometricUsd'] ?? null)) ?>" class="rounded-lg border border-kip-border bg-kip-bg px-3 py-2" />
              <span class="text-xs text-kip-mute">Taps at or under this amount send as soon as the phones touch. Larger taps ask for fingerprint / Face ID first. Set 0 to always ask.</span>
            </label>
            <div>
              <p class="mb-2 text-xs font-bold uppercase tracking-wider text-kip-mute">Visible Networks</p>
              <div class="grid gap-2 sm:grid-cols-2 md:grid-cols-4">
                <?php foreach ($managedChains as $ck => $cLabel): ?>
                  <label class="flex items-center gap-2 rounded-lg border border-kip-border bg-kip-bg px-3 py-2 text-xs">
                    <input type="checkbox" name="enabledChains[]" value="<?= kip_h($ck) ?>" class="h-4 w-4 accent-kip-gold" <?= in_array($ck, $enabledChainsList, true) ? 'checked' : '' ?> />
                    <span><?= kip_h($cLabel) ?></span>
                  </label>
                <?php endforeach; ?>
              </div>
            </div>
            <button class="w-fit rounded-lg bg-kip-gold px-4 py-2 font-semibold text-kip-ink">Save flags &amp; networks</button>
          </form>
        </section>

        <section data-page="maintenance" class="rounded-2xl border border-kip-border bg-kip-card p-6">
          <h2 class="mb-4 text-lg font-semibold text-kip-gold">Maintenance &amp; banner</h2>
          <form method="post" class="grid gap-4">
            <input type="hidden" name="csrf" value="<?= $csrf ?>" />
            <input type="hidden" name="action" value="save_maintenance" />
            <label class="flex items-center gap-3 rounded-lg border border-kip-border bg-kip-bg px-3 py-3">
              <input type="checkbox" name="isUnderMaintenance" class="h-5 w-5 accent-kip-gold" <?= !empty($config['maintenance']['isUnderMaintenance']) ? 'checked' : '' ?> />
              Pause broadcasting (online send / tap)
            </label>
            <label class="text-sm text-kip-mute">Maintenance message
              <textarea name="message" rows="2" class="mt-1 w-full rounded-lg border border-kip-border bg-kip-bg px-3 py-2 text-white"><?= kip_h($config['maintenance']['message']) ?></textarea>
            </label>
            <label class="text-sm text-kip-mute">Announcement banner (shown live in Mobile &amp; Chrome Extension)
              <textarea name="announcement" rows="2" class="mt-1 w-full rounded-lg border border-kip-border bg-kip-bg px-3 py-2 text-white"><?= kip_h($config['maintenance']['announcement']) ?></textarea>
            </label>
            <button class="w-fit rounded-lg bg-kip-gold px-4 py-2 font-semibold text-kip-ink">Save banner</button>
          </form>
        </section>

        <section data-page="version" class="rounded-2xl border border-kip-border bg-kip-card p-6">
          <h2 class="mb-4 text-lg font-semibold text-kip-gold">Version control (Mobile &amp; Chrome Extension)</h2>
          <form method="post" class="grid gap-4 md:grid-cols-3">
            <input type="hidden" name="csrf" value="<?= $csrf ?>" />
            <input type="hidden" name="action" value="save_version" />
            <label class="text-sm text-kip-mute">Mobile min required version
              <input name="minRequiredVersion" value="<?= kip_h($config['versionControl']['minRequiredVersion']) ?>" class="mt-1 w-full rounded-lg border border-kip-border bg-kip-bg px-3 py-2 text-white" />
            </label>
            <label class="text-sm text-kip-mute">Mobile latest version
              <input name="latestVersion" value="<?= kip_h($config['versionControl']['latestVersion']) ?>" class="mt-1 w-full rounded-lg border border-kip-border bg-kip-bg px-3 py-2 text-white" />
            </label>
            <label class="text-sm text-kip-mute">Chrome Extension latest version
              <input name="extensionLatestVersion" value="<?= kip_h($config['versionControl']['extensionLatestVersion'] ?? '1.0.2') ?>" class="mt-1 w-full rounded-lg border border-kip-border bg-kip-bg px-3 py-2 text-white" />
            </label>
            <label class="text-sm text-kip-mute md:col-span-2">Mobile Update URL (App Store / APK)
              <input type="url" name="updateUrl" value="<?= kip_h($config['versionControl']['updateUrl']) ?>" class="mt-1 w-full rounded-lg border border-kip-border bg-kip-bg px-3 py-2 text-white" placeholder="https://…" />
            </label>
            <label class="text-sm text-kip-mute">Chrome Web Store URL
              <input type="url" name="extensionStoreUrl" value="<?= kip_h($config['versionControl']['extensionStoreUrl'] ?? '') ?>" class="mt-1 w-full rounded-lg border border-kip-border bg-kip-bg px-3 py-2 text-white" placeholder="https://chromewebstore.google.com/detail/…" />
            </label>
            <button class="rounded-lg bg-kip-gold px-4 py-2 font-semibold text-kip-ink">Save version</button>
          </form>
        </section>
      </div>
    <?php endif; ?>
  </div>
  </div>
  <script>
    (() => {
      const pages = [...document.querySelectorAll('[data-page]')];
      if (!pages.length) return;
      const nav = document.getElementById('kip-nav');
      const backdrop = document.getElementById('kip-nav-backdrop');
      const links = [...document.querySelectorAll('[data-nav]')];
      const ids = new Set(pages.map((page) => page.dataset.page));
      const storeKey = 'kipAdminPage';

      const setMenu = (open) => {
        nav.classList.toggle('-translate-x-full', !open);
        backdrop.classList.toggle('hidden', !open);
      };

      const show = (id) => {
        if (!ids.has(id)) id = 'overview';
        pages.forEach((page) => page.classList.toggle('is-active', page.dataset.page === id));
        links.forEach((link) => {
          const active = link.dataset.nav === id;
          link.classList.toggle('bg-kip-bg', active);
          link.classList.toggle('border-kip-gold', active);
          link.classList.toggle('text-white', active);
          link.classList.toggle('border-transparent', !active);
          if (active) link.setAttribute('aria-current', 'page');
          else link.removeAttribute('aria-current');
        });
        try { sessionStorage.setItem(storeKey, id); } catch {}
        setMenu(false);
      };

      const fromHash = () => location.hash.replace(/^#/, '');
      let saved = '';
      try { saved = sessionStorage.getItem(storeKey) || ''; } catch {}
      const initial = fromHash() || saved;
      show(initial);
      if (ids.has(initial) && !fromHash()) history.replaceState(null, '', `#${initial}`);

      window.addEventListener('hashchange', () => {
        show(fromHash());
        window.scrollTo({ top: 0 });
      });
      document.querySelector('[data-nav-open]')?.addEventListener('click', () => setMenu(true));
      document.querySelector('[data-nav-close]')?.addEventListener('click', () => setMenu(false));
      backdrop?.addEventListener('click', () => setMenu(false));
      document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') setMenu(false);
      });
    })();

    (() => {
      const chainsEl = document.getElementById('fee-history-chains');
      if (!chainsEl) return;
      const chains = JSON.parse(chainsEl.textContent || '[]');
      const $ = (id) => document.getElementById(id);
      const els = {
        chain: $('fh-chain'), token: $('fh-token'), from: $('fh-from'), to: $('fh-to'),
        min: $('fh-min'), max: $('fh-max'), search: $('fh-search'), status: $('fh-status'), verified: $('fh-verified'),
        totals: $('fh-totals'), errors: $('fh-errors'), rows: $('fh-rows'), count: $('fh-count'),
        prev: $('fh-prev'), next: $('fh-next'), load: $('fee-history-load'),
      };
      const PAGE_SIZE = 50;
      const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
      const short = (value) => (value && value.length > 14 ? `${value.slice(0, 8)}…${value.slice(-6)}` : value || '');
      const fmt = (n) => (Number.isFinite(n) ? n.toLocaleString(undefined, { maximumFractionDigits: 6 }) : '0');
      let all = [];
      let filtered = [];
      let page = 0;
      let loaded = false;
      let loading = false;

      const load = async () => {
        if (loading) return;
        loading = true;
        loaded = true;
        els.load.disabled = true;
        els.load.textContent = 'Loading…';
        els.errors.innerHTML = '';
        els.status.textContent = 'Reading the blockchain…';
        const results = await Promise.all(chains.map(async (chain) => {
          if (!chain.indexed) return { ok: true, chain: chain.key, chainName: chain.name, rows: [], note: 'Fee history for this network is not indexed yet.' };
          try {
            const response = await fetch(`index.php?ajax=fee_history&chain=${encodeURIComponent(chain.key)}`, { cache: 'no-store', headers: { Accept: 'application/json' } });
            const body = await response.json();
            if (response.status === 401) throw new Error('Session expired. Reload and log in.');
            return { ...body, chainName: body.chainName || chain.name };
          } catch (error) {
            return { ok: false, chain: chain.key, chainName: chain.name, error: error instanceof Error ? error.message : 'Load failed.' };
          }
        }));
        all = [];
        const notes = [];
        for (const result of results) {
          if (!result.ok) {
            notes.push(`<div class="rounded-lg border border-red-700/60 bg-red-950/40 px-3 py-2 text-xs text-red-300">${esc(result.chainName)}: ${esc(result.error)}</div>`);
            continue;
          }
          if (result.note) {
            notes.push(`<div class="rounded-lg border border-kip-border bg-kip-bg px-3 py-2 text-xs text-kip-mute">${esc(result.chainName)}: ${esc(result.note)}</div>`);
          }
          for (const row of result.rows || []) {
            all.push({ ...row, chain: result.chain, chainName: result.chainName, value: Number(row.amount) });
          }
        }
        all.sort((a, b) => (a.time < b.time ? 1 : a.time > b.time ? -1 : 0));
        els.errors.innerHTML = notes.join('');
        const tokens = [...new Set(all.map((row) => row.token))].sort();
        const keep = els.token.value;
        els.token.innerHTML = '<option value="">All tokens</option>' + tokens.map((t) => `<option value="${esc(t)}">${esc(t)}</option>`).join('');
        if (tokens.includes(keep)) els.token.value = keep;
        els.status.textContent = `Updated ${new Date().toLocaleTimeString()}`;
        els.load.disabled = false;
        els.load.textContent = 'Refresh';
        loading = false;
        apply();
      };

      const apply = () => {
        const chain = els.chain.value;
        const token = els.token.value;
        const from = els.from.value ? `${els.from.value}T00:00:00` : '';
        const to = els.to.value ? `${els.to.value}T23:59:59.999` : '';
        const min = els.min.value === '' ? null : Number(els.min.value);
        const max = els.max.value === '' ? null : Number(els.max.value);
        const q = els.search.value.trim().toLowerCase();
        const verifiedOnly = els.verified.checked;
        filtered = all.filter((row) =>
          (!verifiedOnly || row.verified) &&
          (!chain || row.chain === chain) &&
          (!token || row.token === token) &&
          (!from || row.time >= from) &&
          (!to || row.time.slice(0, 19) <= to) &&
          (min === null || row.value >= min) &&
          (max === null || row.value <= max) &&
          (!q || row.from.includes(q) || row.hash.includes(q))
        );
        page = 0;
        renderTotals();
        renderRows();
      };

      const renderTotals = () => {
        const sums = new Map();
        for (const row of filtered) {
          const key = `${row.chain}|${row.contract || 'native'}`;
          const entry = sums.get(key) || { chain: row.chainName, token: row.token, verified: row.verified, total: 0, count: 0 };
          entry.total += row.value;
          entry.count += 1;
          sums.set(key, entry);
        }
        const cards = [...sums.values()].sort((a, b) => b.count - a.count);
        els.totals.innerHTML = cards.length
          ? cards.map((c) => `<div class="rounded-xl border ${c.verified ? 'border-kip-border' : 'border-amber-600/60'} bg-kip-bg p-3"><div class="text-xs text-kip-mute">${esc(c.chain)}${c.verified ? '' : ' · <span class="text-amber-300">unverified token</span>'}</div><div class="text-lg font-semibold text-white">${fmt(c.total)} <span class="text-kip-gold">${esc(c.token)}</span></div><div class="text-xs text-kip-mute">${c.count} transaction${c.count === 1 ? '' : 's'}</div></div>`).join('')
          : '';
      };

      const renderRows = () => {
        const pages = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
        page = Math.min(page, pages - 1);
        const slice = filtered.slice(page * PAGE_SIZE, page * PAGE_SIZE + PAGE_SIZE);
        els.rows.innerHTML = slice.length
          ? slice.map((row) => `<tr class="hover:bg-kip-bg/60">
              <td class="whitespace-nowrap px-3 py-2 text-kip-mute">${esc(row.time.replace('T', ' ').replace(/\.\d+Z$|Z$/, ''))}</td>
              <td class="whitespace-nowrap px-3 py-2">${esc(row.chainName)}</td>
              <td class="whitespace-nowrap px-3 py-2 text-right font-mono text-white">${esc(row.amount)}</td>
              <td class="whitespace-nowrap px-3 py-2 text-kip-gold" title="${esc(row.contract || 'Native coin')}">${esc(row.token)}${row.verified ? '' : ' <span class="ml-1 rounded border border-amber-600/60 bg-amber-950/40 px-1.5 py-0.5 text-[10px] font-bold uppercase text-amber-300">Unverified</span>'}</td>
              <td class="whitespace-nowrap px-3 py-2 font-mono"><a class="hover:text-kip-gold" href="${esc(row.payerUrl)}" target="_blank" rel="noopener" title="${esc(row.from)}">${esc(short(row.from))}</a></td>
              <td class="whitespace-nowrap px-3 py-2 font-mono"><a class="text-kip-gold hover:underline" href="${esc(row.url)}" target="_blank" rel="noopener" title="${esc(row.hash)}">${esc(short(row.hash))} ↗</a></td>
            </tr>`).join('')
          : `<tr><td colspan="6" class="px-3 py-6 text-center text-kip-mute">${loading ? 'Loading…' : (all.length ? 'No fee transactions match these filters.' : 'No fee transactions found yet.')}</td></tr>`;
        els.count.textContent = filtered.length
          ? `Showing ${page * PAGE_SIZE + 1}–${page * PAGE_SIZE + slice.length} of ${filtered.length}${filtered.length !== all.length ? ` (filtered from ${all.length})` : ''}`
          : '';
        els.prev.disabled = page === 0;
        els.next.disabled = page >= pages - 1;
      };

      const csv = () => {
        const cell = (v) => `"${String(v ?? '').replace(/"/g, '""')}"`;
        const lines = [['Time (UTC)', 'Network', 'Amount', 'Token', 'Verified', 'Token contract', 'Paid by', 'Tx hash', 'Explorer'].map(cell).join(',')];
        for (const row of filtered) {
          lines.push([row.time, row.chainName, row.amount, row.token, row.verified ? 'yes' : 'no', row.contract || '', row.from, row.hash, row.url].map(cell).join(','));
        }
        const blob = new Blob([lines.join('\n')], { type: 'text/csv' });
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = `kip-service-fees-${new Date().toISOString().slice(0, 10)}.csv`;
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
      };

      [els.chain, els.token, els.from, els.to, els.verified].forEach((el) => el.addEventListener('change', apply));
      [els.min, els.max, els.search].forEach((el) => el.addEventListener('input', apply));
      $('fh-reset').addEventListener('click', () => {
        [els.chain, els.token, els.from, els.to, els.min, els.max, els.search].forEach((el) => { el.value = ''; });
        els.verified.checked = true;
        apply();
      });
      $('fh-csv').addEventListener('click', csv);
      els.prev.addEventListener('click', () => { page -= 1; renderRows(); });
      els.next.addEventListener('click', () => { page += 1; renderRows(); });
      els.load.addEventListener('click', load);

      const maybeLoad = () => {
        if (!loaded && location.hash === '#fee-history') void load();
      };
      window.addEventListener('hashchange', maybeLoad);
      maybeLoad();
      renderRows();
    })();

    (() => {
      const grid = document.getElementById('gas-health-grid');
      if (!grid) return;

      const cards = [...grid.querySelectorAll('[data-chain]')];
      const refreshAllButton = document.getElementById('gas-health-refresh');
      const summary = document.getElementById('gas-health-summary');
      const updated = document.getElementById('gas-health-updated');
      let refreshRunning = false;

      const statusMeta = {
        ready: ['Ready', 'border-emerald-700/60 bg-emerald-950/40 text-emerald-300'],
        'funded-disabled': ['Funded · Disabled', 'border-slate-600 bg-slate-800 text-slate-300'],
        'low-funds': ['Low balance', 'border-amber-600/60 bg-amber-950/40 text-amber-300'],
        unfunded: ['Empty', 'border-red-700/60 bg-red-950/40 text-red-300'],
        unconfigured: ['Not configured', 'border-red-700/60 bg-red-950/40 text-red-300'],
        'rpc-error': ['RPC error', 'border-red-700/60 bg-red-950/40 text-red-300'],
        disabled: ['Disabled', 'border-slate-600 bg-slate-800 text-slate-300'],
        unchecked: ['Checking', 'border-kip-border text-kip-mute'],
      };

      const setStatus = (card, status) => {
        const badge = card.querySelector('.gas-health-status');
        const [label, classes] = statusMeta[status] || [status || 'Unknown', 'border-kip-border text-kip-mute'];
        badge.className = `gas-health-status rounded-full border px-2 py-1 text-[10px] font-bold uppercase tracking-wide ${classes}`;
        badge.textContent = label;
        card.dataset.status = status;
      };

      const formatRaw = (raw, decimals, maxFraction = 12) => {
        try {
          const value = BigInt(String(raw || '0'));
          if (decimals <= 0) return value.toString();
          const padded = value.toString().padStart(decimals + 1, '0');
          const whole = padded.slice(0, -decimals);
          const fraction = padded.slice(-decimals, -decimals + maxFraction).replace(/0+$/, '');
          return fraction ? `${whole}.${fraction}` : whole;
        } catch {
          return '0';
        }
      };

      const refreshCard = async (card) => {
        const chain = card.dataset.chain;
        const errorBox = card.querySelector('.gas-health-error');
        const rawBox = card.querySelector('.gas-health-raw');
        setStatus(card, 'unchecked');
        errorBox.classList.add('hidden');
        rawBox.textContent = 'Checking blockchain…';
        try {
          const response = await fetch(`api.php?action=gas_health&chain=${encodeURIComponent(chain)}`, {
            cache: 'no-store',
            headers: { Accept: 'application/json' },
          });
          const payload = await response.json();
          const row = payload?.chains?.[chain];
          if (!response.ok || !payload?.ok || !row) {
            throw new Error(payload?.error || 'Balance check failed.');
          }
          const balance = row.balance ?? formatRaw(row.balanceRaw, Number(row.decimals || 0));
          card.querySelector('.gas-health-balance').textContent = `${balance} ${row.symbol}`;
          rawBox.textContent = row.balanceRaw == null
            ? 'Balance unavailable'
            : `Raw: ${row.balanceRaw} · Recommended minimum: ${row.minimumRecommended} ${row.symbol}`;
          const addressBox = card.querySelector('.gas-health-address');
          addressBox.textContent = row.address || 'Not configured';
          const copyButton = card.querySelector('[data-copy-address]');
          copyButton.disabled = !row.address;
          if (card.classList.contains('is-flipped')) renderQr(card);
          setStatus(card, row.status);
          if (row.error) {
            errorBox.textContent = row.error;
            errorBox.classList.remove('hidden');
          }
        } catch (error) {
          setStatus(card, 'rpc-error');
          rawBox.textContent = 'Could not load live balance.';
          errorBox.textContent = error instanceof Error ? error.message : 'Balance check failed.';
          errorBox.classList.remove('hidden');
        }
      };

      const updateSummary = () => {
        const statuses = cards.map((card) => card.dataset.status || 'unchecked');
        const ready = statuses.filter((status) => status === 'ready' || status === 'funded-disabled').length;
        const warnings = statuses.filter((status) => ['low-funds', 'unfunded', 'unconfigured', 'rpc-error'].includes(status)).length;
        summary.textContent = `${ready}/${cards.length} wallets funded${warnings ? ` · ${warnings} need attention` : ''}`;
        updated.textContent = `Updated ${new Date().toLocaleTimeString()}`;
      };

      const refreshAll = async () => {
        if (refreshRunning) return;
        refreshRunning = true;
        if (refreshAllButton) {
          refreshAllButton.disabled = true;
          refreshAllButton.textContent = 'Refreshing…';
        }
        await Promise.allSettled(cards.map(refreshCard));
        updateSummary();
        refreshRunning = false;
        if (refreshAllButton) {
          refreshAllButton.disabled = false;
          refreshAllButton.textContent = 'Refresh balances';
        }
      };

      const renderQr = (card) => {
        const address = card.querySelector('.gas-health-address').textContent.trim();
        const box = card.querySelector('.gas-qr');
        const label = card.querySelector('.gas-qr-address');
        const configured = address && address !== 'Not configured';
        if (box.dataset.qrFor === address) return;
        box.dataset.qrFor = address;
        label.textContent = configured ? address : '';
        if (!configured) {
          box.textContent = 'Deposit address not configured';
          return;
        }
        if (typeof window.qrcode !== 'function') {
          box.dataset.qrFor = '';
          box.textContent = 'QR code unavailable. Copy the address instead.';
          return;
        }
        const qr = window.qrcode(0, 'M');
        qr.addData(address);
        qr.make();
        box.innerHTML = qr.createSvgTag({ cellSize: 4, margin: 4, scalable: true });
        const svg = box.querySelector('svg');
        svg?.setAttribute('role', 'img');
        svg?.setAttribute('aria-label', `QR code for ${address}`);
        svg?.querySelector('rect')?.setAttribute('fill', '#ffffff');
      };

      const toggleFlip = (card) => {
        const flipped = !card.classList.contains('is-flipped');
        if (flipped) renderQr(card);
        card.classList.toggle('is-flipped', flipped);
        card.setAttribute('aria-pressed', String(flipped));
        card.querySelector('.gas-flip-front').setAttribute('aria-hidden', String(flipped));
        card.querySelector('.gas-flip-back').setAttribute('aria-hidden', String(!flipped));
      };

      grid.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter' && event.key !== ' ') return;
        const card = event.target.closest('.gas-flip');
        if (!card || event.target !== card) return;
        event.preventDefault();
        toggleFlip(card);
      });

      grid.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-copy-address]');
        if (!button) {
          const card = event.target.closest('.gas-flip');
          const selecting = String(window.getSelection?.() || '').length > 0;
          if (card && !selecting && !event.target.closest('button, a, input')) toggleFlip(card);
          return;
        }
        if (button.disabled) return;
        const address = button.closest('[data-chain]').querySelector('.gas-health-address').textContent.trim();
        if (!address || address === 'Not configured') return;
        try {
          await navigator.clipboard.writeText(address);
          button.textContent = 'Copied';
          setTimeout(() => { button.textContent = 'Copy address'; }, 1400);
        } catch {
          button.textContent = 'Select address above';
        }
      });

      document.querySelectorAll('[data-refresh-gas-chain]').forEach((button) => {
        button.addEventListener('click', async () => {
          const card = grid.querySelector(`[data-chain="${button.dataset.refreshGasChain}"]`);
          if (!card) return;
          await refreshCard(card);
          updateSummary();
          card.scrollIntoView({ behavior: 'smooth', block: 'center' });
        });
      });
      refreshAllButton?.addEventListener('click', refreshAll);
      document.addEventListener('visibilitychange', () => {
        if (!document.hidden) void refreshAll();
      });
      void refreshAll();
      setInterval(() => {
        if (!document.hidden) void refreshAll();
      }, 30000);
    })();

    (() => {
      const rows = [...document.querySelectorAll('[data-gas-policy]')];
      if (!rows.length) return;

      const applyMode = (row) => {
        const fixed = row.querySelector('[data-gas-mode]').value === 'fixed';
        row.querySelectorAll('[data-fixed-only]').forEach((el) => el.classList.toggle('opacity-40', !fixed));
        row.querySelectorAll('[data-dynamic-only]').forEach((el) => el.classList.toggle('opacity-40', fixed));
      };
      rows.forEach((row) => {
        applyMode(row);
        row.querySelector('[data-gas-mode]').addEventListener('change', () => applyMode(row));
      });
      document.querySelectorAll('[data-gas-mode-all]').forEach((button) => {
        button.addEventListener('click', () => {
          rows.forEach((row) => {
            row.querySelector('[data-gas-mode]').value = button.dataset.gasModeAll;
            applyMode(row);
          });
        });
      });

      const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
      const usd = (value) => (value == null ? '' : ` (~$${esc(value)})`);

      rows.forEach((row) => {
        const button = row.querySelector('[data-gas-quote]');
        const out = row.querySelector('.gas-quote-out');
        button.addEventListener('click', async () => {
          out.classList.remove('hidden');
          out.textContent = 'Estimating live network fee…';
          const params = new URLSearchParams({ action: 'gas_quote', chainId: row.dataset.chainId, exactFee: '1' });
          const address = document.getElementById('gas-quote-address')?.value.trim();
          if (address) params.set('userAddress', address);
          try {
            const response = await fetch(`api.php?${params}`, { cache: 'no-store', headers: { Accept: 'application/json' } });
            const q = await response.json();
            if (!response.ok || !q?.ok) throw new Error(q?.error || 'Quote failed.');
            const sym = esc(q.symbol);
            const lines = [
              `<span class="text-white">${q.mode === 'fixed' ? 'Fixed Target' : 'Dynamic (1-Tx Exact)'}</span>${q.enabled ? '' : ' · <span class="text-amber-300">chain disabled</span>'} · estimate source: ${esc(q.estimate.source)}`,
              `1-tx fee ${esc(q.estimate.fee)} ${sym}${q.estimate.reserveRaw !== '0' ? ` + required minimum ${esc(q.estimate.reserve)} ${sym}` : ''} · +${esc(q.bufferPct)}% buffer → needs ${esc(q.required)} ${sym}${usd(q.requiredUsd)}`,
              `Wallet holds ${esc(q.userBalance)} ${sym} → ${q.wouldSend ? `<span class="text-emerald-300">would send ${esc(q.topup)} ${sym}${usd(q.topupUsd)}</span>` : (q.blocked ? `<span class="text-red-300">${esc(q.blocked)}</span>` : 'no top-up needed')}`,
              `Cap ${esc(q.caps.effectiveCap)} ${sym}${usd(q.caps.effectiveCapUsd)} from ${q.caps.capSource === 'maxUsd' ? `Max USD $${esc(q.caps.maxUsd)}` : 'Maximum top-up'}${q.priceUsd ? ` · ${sym} $${esc(q.priceUsd)}` : ''}${q.caps.note ? ` · ${esc(q.caps.note)}` : ''}`,
            ];
            out.innerHTML = lines.map((line) => `<div>${line}</div>`).join('');
          } catch (error) {
            out.innerHTML = `<span class="text-red-300">${esc(error instanceof Error ? error.message : 'Quote failed.')}</span>`;
          }
        });
      });
    })();
  </script>
</body>
</html>
