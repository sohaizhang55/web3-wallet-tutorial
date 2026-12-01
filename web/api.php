<?php
/**
 * 网页版后端：把各功能的 PHP 逻辑包成一组 JSON 接口，给 web/pages/*.html 调用。
 * 链上逻辑一行没改，全部复用 ../src 里的类——这个文件只做「收参数 → 调已有代码 → 返回 JSON」。
 *
 * 启动：  python server.py      （在项目根目录执行，见 server.py）
 * 然后浏览器打开 http://127.0.0.1:8000
 * server.py 把 /api/<action> 通过 php-cgi 转到本文件，等价于 api.php?action=<action>。
 *
 * 多网络：连链的接口都带 ?network=<config.php 里 networks 的键>，不带就用 default_network。
 * 钱包（地址/私钥）和网络无关，所有 EVM 链共用同一份 wallets/。
 *
 * 安全说明（仅测试网教学）：
 *   - 转账用的私钥从后端 wallets/<地址>.json 读，前端只传「地址」，不传私钥、不传文件路径。
 *   - 地址一律用正则校验 + 只在 wallet_dir 里按地址名拼文件，杜绝路径穿越读任意文件。
 *   - 列钱包只返回地址，绝不把私钥/助记词发给前端。
 *   - 网络只能从 config.php 的白名单里选，前端传不了任意 RPC 地址。
 */

require __DIR__ . '/../bootstrap.php';

use App\Wallet;
use App\Rpc;
use App\Erc20;
use App\Signer;
use App\Signature;
use App\Hd;
use App\Num;

$config = require __DIR__ . '/../config.php';

header('Content-Type: application/json; charset=utf-8');

/** 统一成功返回 */
function ok(array $data = []): void
{
    echo json_encode(['ok' => true] + $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** 统一失败返回 */
function fail(string $msg, int $code = 400): void
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

/** 读 JSON body（POST 用） */
function body(): array
{
    $raw = file_get_contents('php://input');
    $j   = json_decode($raw, true);
    return is_array($j) ? $j : [];
}

/** 校验以太坊地址格式，返回小写 */
function cleanAddress(?string $addr): string
{
    $addr = trim((string) $addr);
    if (!preg_match('/^0x[0-9a-fA-F]{40}$/', $addr)) {
        fail("地址格式不对（应为 0x 开头的 40 位十六进制）: {$addr}");
    }
    return strtolower($addr);
}

/**
 * 按地址名在 wallet_dir 里读钱包文件（防路径穿越的唯一入口）。
 * 前端永远只给地址，这里自己拼路径，所以拼不出 ../ 之类的东西。
 */
function loadWallet(array $config, ?string $addr): array
{
    $addr = cleanAddress($addr);
    $file = rtrim($config['wallet_dir'], '/\\') . '/' . $addr . '.json';
    if (!is_file($file)) {
        fail("后端没有这个钱包文件: {$addr}.json（先用「创建钱包」或「HD 钱包」生成）", 404);
    }
    $w = json_decode(file_get_contents($file), true);
    if (!isset($w['privateKey'], $w['address'])) {
        fail("钱包文件损坏: {$addr}.json");
    }
    return $w;
}

/**
 * 取本次请求要用的网络配置。只认 config.php 里有的键（白名单），未知的直接报错。
 */
function network(array $config): array
{
    $key = (string) ($_GET['network'] ?? '');
    if ($key === '') {
        $key = $config['default_network'];
    }
    if (!isset($config['networks'][$key])) {
        fail("未知网络: {$key}（可选: " . implode(', ', array_keys($config['networks'])) . "）");
    }
    return ['key' => $key] + $config['networks'][$key];
}

/**
 * 解析表单里的一个 topic 输入：
 *   ""                    → null（任意）
 *   "0x" + 64 位 hex      → 原样（32 字节 topic）
 *   "0x" + 40 位 hex      → 地址，左补 0 到 32 字节（indexed address 参数在 topic 里就长这样）
 *   用逗号分隔多个        → 数组，表示「或」
 */
function parseTopic(string $raw, int $i)
{
    $parts = array_values(array_filter(array_map('trim', explode(',', $raw)), 'strlen'));
    if (!$parts) {
        return null;
    }
    $out = [];
    foreach ($parts as $p) {
        if (preg_match('/^0x[0-9a-fA-F]{64}$/', $p)) {
            $out[] = strtolower($p);
        } elseif (preg_match('/^0x[0-9a-fA-F]{40}$/', $p)) {
            $out[] = '0x' . str_pad(strtolower(substr($p, 2)), 64, '0', STR_PAD_LEFT);
        } else {
            fail("topic{$i} 格式不对（要 0x+64 位 hex，或 0x+40 位地址）: {$p}");
        }
    }
    return count($out) === 1 ? $out[0] : $out;
}

/**
 * 认得的事件就顺手解码，认不得的返回 null（前端显示原始 topics/data）。
 * 事件签名的 keccak256 就是 topic0，所以「认得」= 查表。
 */
function decodeEvent(Rpc $rpc, array $log): ?array
{
    static $known = null, $tokens = [];
    $known ??= [
        Erc20::eventTopic('Transfer(address,address,uint256)') => ['Transfer', ['from', 'to']],
        Erc20::eventTopic('Approval(address,address,uint256)') => ['Approval', ['owner', 'spender']],
    ];

    $t = $log['topics'];
    if (!isset($t[0], $known[strtolower($t[0])])) {
        return null;
    }
    [$name, $keys] = $known[strtolower($t[0])];
    $ev = ['name' => $name];
    if (count($t) < 3) {
        return $ev; // 参数没 indexed，不按标准布局，只给名字
    }
    $ev[$keys[0]] = Erc20::topicToAddress($t[1]);
    $ev[$keys[1]] = Erc20::topicToAddress($t[2]);

    if (count($t) === 4) {
        // ERC721 的 Transfer/Approval：第 3 个参数 tokenId 也是 indexed，在 topic3
        $ev['tokenId'] = Num::hexToDec($t[3]);
        return $ev;
    }

    // ERC20：金额在 data 里。按合约查一次 symbol/decimals（缓存；查不到就给原始整数）
    $raw  = Num::hexToDec($log['data'] === '0x' ? '0x0' : $log['data']);
    $addr = strtolower($log['address']);
    if (!array_key_exists($addr, $tokens) && count($tokens) < 10) {
        try {
            $e   = new Erc20($rpc, $addr);
            $sym = $e->symbol();
            $tokens[$addr] = $sym === '' ? null : ['symbol' => $sym, 'decimals' => $e->decimals()];
        } catch (\Throwable) {
            $tokens[$addr] = null; // 不是 ERC20（或调用失败）就不解金额
        }
    }
    $info = $tokens[$addr] ?? null;
    if ($name === 'Approval' && bccomp($raw, bcpow('2', '255')) >= 0) {
        // 授权额度 ≈ uint256 最大值：DApp 常见的「无限授权」，对方可以随时转走你这个代币的全部余额。
        // 用 ≥ 2^255 判断而不是 == 2^256-1：有的代币每次 transferFrom 后会再发 Approval 报告剩余额度（最大值减去已花的）
        $ev['value'] = '无限授权（≈ uint256 最大值）' . ($info ? ' ' . $info['symbol'] : '');
        return $ev;
    }
    $ev['value'] = $info ? Num::fromUnits($raw, $info['decimals']) . ' ' . $info['symbol'] : $raw . '（原始整数）';
    return $ev;
}

$action = $_GET['action'] ?? '';

try {
    switch ($action) {

        // ---- 网络列表（给前端下拉框和页面文字用；不含 RPC 地址） ----
        case 'config': {
            $nets = [];
            foreach ($config['networks'] as $key => $n) {
                $nets[] = [
                    'key'          => $key,
                    'label'        => $n['label'],
                    'chain'        => $n['chain'],
                    'chainId'      => $n['chain_id'],
                    'native'       => $n['native_symbol'],
                    'explorer'     => $n['explorer'],
                    'faucet'       => $n['faucet'],
                    // ws 地址给前端用来做 eth_subscribe（公共节点、无 key 才这样直接给）
                    'ws'           => $n['ws_url'] ?? '',
                    'token'        => $n['demo_erc20'],
                    'tokenSymbol'  => $n['demo_symbol'],
                    'lookback'     => $n['lookback'],
                    'maxLookback'  => $n['max_lookback'],
                ];
            }
            ok(['default' => $config['default_network'], 'networks' => $nets]);
        }

        // ---- 列出后端已有钱包（只给地址，不给私钥） ----
        case 'wallets': {
            $dir   = rtrim($config['wallet_dir'], '/\\');
            $items = [];
            foreach (glob($dir . '/0x*.json') ?: [] as $f) {
                $w = json_decode(@file_get_contents($f), true);
                if (isset($w['address'])) {
                    $items[] = [
                        'address' => $w['address'],
                        'hd'      => isset($w['mnemonic']), // 是不是 HD 钱包派生来的
                    ];
                }
            }
            ok(['wallets' => $items]);
        }

        // ---- 创建钱包 ----
        case 'create_wallet': {
            $net    = network($config);
            $wallet = Wallet::create();
            $dir    = rtrim($config['wallet_dir'], '/\\');
            if (!is_dir($dir)) {
                mkdir($dir, 0700, true);
            }
            $file = $dir . '/' . strtolower($wallet->address) . '.json';
            file_put_contents($file, json_encode([
                'address'    => $wallet->address,
                'privateKey' => '0x' . $wallet->privateKey,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            ok([
                'address'    => $wallet->address,
                'privateKey' => '0x' . $wallet->privateKey,
                'faucet'     => $net['faucet'],
            ]);
        }

        // ---- HD 钱包（生成/恢复 + 派生前 5 个地址） ----
        case 'hd_create': {
            $in       = body();
            $hd       = new Hd();
            $mnemonic = trim((string) ($in['mnemonic'] ?? ''));
            $isRecover = $mnemonic !== '';
            if (!$isRecover) {
                $mnemonic = $hd->generateMnemonic();
            }

            $accounts = [];
            for ($i = 0; $i < 5; $i++) {
                $accounts[] = ['index' => $i, 'address' => $hd->deriveEth($mnemonic, $i)->address];
            }

            // account 0 存成钱包文件，方便其它功能直接用
            $w0  = $hd->deriveEth($mnemonic, 0);
            $dir = rtrim($config['wallet_dir'], '/\\');
            if (!is_dir($dir)) {
                mkdir($dir, 0700, true);
            }
            $file = $dir . '/' . strtolower($w0->address) . '.json';
            file_put_contents($file, json_encode([
                'mnemonic'   => $mnemonic,
                'path'       => "m/44'/60'/0'/0/0",
                'address'    => $w0->address,
                'privateKey' => '0x' . $w0->privateKey,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            ok([
                'recover'  => $isRecover,
                'mnemonic' => $mnemonic,
                'accounts' => $accounts,
                'saved'    => $w0->address,
            ]);
        }

        // ---- 查余额 ----
        case 'balance': {
            $net   = network($config);
            $addr  = cleanAddress($_GET['address'] ?? null);
            $rpc   = new Rpc($net['rpc_url']);
            $erc20 = new Erc20($rpc, $net['demo_erc20']);

            $wei = Num::hexToDec($rpc->getBalance($addr));
            ok([
                'network' => $net['label'],
                'block'   => $rpc->blockNumber(),
                'address' => $addr,
                'native'  => ['symbol' => $net['native_symbol'], 'balance' => Num::fromUnits($wei, 18)],
                'token'   => [
                    'symbol'   => $erc20->symbol(),
                    'balance'  => Num::fromUnits($erc20->balanceOf($addr), $erc20->decimals()),
                    'contract' => $erc20->address(),
                ],
            ]);
        }

        // ---- Logs：eth_getLogs，按 token(合约) + topic0~3 过滤 ----
        case 'logs': {
            $net      = network($config);
            $lookback = (int) ($_GET['lookback'] ?? $net['lookback']);
            $lookback = max(100, min($lookback, $net['max_lookback'])); // 节点对 eth_getLogs 范围有限制

            // token = 发出日志的合约地址；留空 = 任意合约
            $token = trim((string) ($_GET['token'] ?? ''));
            $token = $token === '' ? null : cleanAddress($token);

            // topics[i]：null = 任意；字符串 = 必须等于；数组 = 等于其中任一个（或）
            $topics = [];
            for ($i = 0; $i < 4; $i++) {
                $topics[$i] = parseTopic((string) ($_GET["topic{$i}"] ?? ''), $i);
            }
            while ($topics && end($topics) === null) {
                array_pop($topics); // 末尾的「任意」可以省略
            }
            if ($token === null && !$topics) {
                fail('token 和 topic 至少填一个，否则会把这段区块里全链的日志都拉回来');
            }

            $rpc    = new Rpc($net['rpc_url']);
            $latest = $rpc->blockNumber();
            $from   = max(0, $latest - $lookback);

            $filter = [
                'fromBlock' => Num::decToHex((string) $from),
                'toBlock'   => 'latest',
                'topics'    => $topics,
            ];
            if ($token !== null) {
                $filter['address'] = $token;
            }
            try {
                $logs = $rpc->getLogs($filter);
            } catch (\Throwable $e) {
                if ($token === null) {
                    fail($e->getMessage() . "\n\n不填 token 就是查任意合约，公共节点通常不允许（要求指定合约地址）；填上 token 或换自己的节点。", 500);
                }
                throw $e;
            }
            $total = count($logs);
            $logs  = array_slice(array_reverse($logs), 0, 200); // 新的在前，最多回 200 条

            $out = [];
            foreach ($logs as $log) {
                $out[] = [
                    'contract' => Wallet::toChecksumAddress($log['address']),
                    'block'    => hexdec($log['blockNumber']),
                    'logIndex' => hexdec($log['logIndex']),
                    'tx'       => $log['transactionHash'],
                    'url'      => $net['explorer'] . '/tx/' . $log['transactionHash'],
                    'topics'   => $log['topics'],
                    'data'     => $log['data'],
                    'event'    => decodeEvent($rpc, $log),
                ];
            }

            ok([
                'network'   => $net['label'],
                'filter'    => $filter,
                'fromBlock' => $from,
                'toBlock'   => $latest,
                'total'     => $total,
                'count'     => count($out),
                'logs'      => $out,
            ]);
        }

        // ---- 转账（私钥从后端钱包文件读） ----
        case 'send': {
            $net    = network($config);
            $in     = body();
            $w      = loadWallet($config, $in['address'] ?? null); // 发送方
            $to     = cleanAddress($in['to'] ?? null);             // 收款方
            $amount = trim((string) ($in['amount'] ?? ''));
            $token  = trim((string) ($in['token'] ?? ''));         // 空=转原生币（ETH / BNB）

            if ($amount === '' || !preg_match('/^\d+(\.\d+)?$/', $amount)) {
                fail("金额格式不对: {$amount}");
            }

            $rpc    = new Rpc($net['rpc_url']);
            $signer = new Signer($rpc, $net['chain_id']);

            if ($token !== '') {
                $token = cleanAddress($token);
                $erc20 = new Erc20($rpc, $token);
                $txTo    = $token;
                $txValue = '0x0';
                $txData  = $erc20->transferData($to, Num::toUnits($amount, $erc20->decimals()));
                $label   = $amount . ' ' . $erc20->symbol();
            } else {
                $txTo    = $to;
                $txValue = Num::decToHex(Num::toUnits($amount, 18));
                $txData  = '0x';
                $label   = $amount . ' ' . $net['native_symbol'];
            }

            $txid = $signer->send($w['privateKey'], $w['address'], $txTo, $txValue, $txData);
            ok([
                'txid'  => $txid,
                'label' => $label,
                'from'  => $w['address'],
                'to'    => $to,
                'network' => $net['label'],
                'url'   => $net['explorer'] . '/tx/' . $txid,
            ]);
        }

        // ---- 签名登录（签名 + 反推 + 验签，一次演示完） ----
        case 'sign': {
            $in      = body();
            $w       = loadWallet($config, $in['address'] ?? null);
            $message = (string) ($in['message'] ?? '');
            if ($message === '') {
                $message = "登录 example.com\n地址: {$w['address']}\n时间: " . date('c');
            }

            $sig       = new Signature();
            $signature = $sig->sign($message, $w['privateKey']);
            $recovered = $sig->recover($message, $signature);
            $verified  = $sig->verify($message, $signature, $w['address']);
            // 演示：消息被改一个字，验签应失败
            $tampered  = $sig->verify($message . ' ', $signature, $w['address']);

            ok([
                'message'   => $message,
                'signature' => $signature,
                'recovered' => $recovered,
                'claimed'   => $w['address'],
                'verified'  => $verified,
                'tampered'  => $tampered, // 期望 false
            ]);
        }

        default:
            fail("未知 action: {$action}", 404);
    }
} catch (\Throwable $e) {
    fail($e->getMessage(), 500);
}
