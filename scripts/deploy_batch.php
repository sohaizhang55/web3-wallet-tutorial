<?php
/**
 * 部署 EIP-7702 批量执行器（src/Batch.php 里那段字节码）到某个网络。
 *
 * 用法（在项目根目录）：
 *   php scripts/deploy_batch.php <network> <部署方地址> [--sponsor]
 *   例： php scripts/deploy_batch.php sepolia 0xYourWalletWithSepoliaETH            # 自付版
 *       php scripts/deploy_batch.php sepolia 0xYourWalletWithSepoliaETH --sponsor  # 代付验签版
 *
 * 部署方钱包要在 wallets/ 里、且该网络上有一点原生币付 gas。
 * 成功后把打印出来的 contractAddress 填回 config.php 对应网络的
 * batch_executor（自付版）或 sponsor_executor（代付版）。
 *
 * 这是「合约创建」交易：to 留空，data = Batch::INIT。创建交易的合约地址由
 * (部署方地址, nonce) 决定，上链后从回执的 contractAddress 读。
 */
require __DIR__ . '/../bootstrap.php';

use App\Rpc;
use App\Num;
use App\Batch;
use Web3p\EthereumTx\Transaction;

$config = require __DIR__ . '/../config.php';

$netKey  = $argv[1] ?? '';
$addr    = strtolower($argv[2] ?? '');
$sponsor = in_array('--sponsor', $argv, true);
$INIT    = $sponsor ? Batch::SPONSOR_INIT    : Batch::INIT;
$RUNTIME = $sponsor ? Batch::SPONSOR_RUNTIME : Batch::RUNTIME;
$slot    = $sponsor ? 'sponsor_executor'     : 'batch_executor';
if (!isset($config['networks'][$netKey])) {
    fwrite(STDERR, "未知网络: {$netKey}（可选: " . implode(', ', array_keys($config['networks'])) . "）\n");
    exit(1);
}
$net = $config['networks'][$netKey];

$file = rtrim($config['wallet_dir'], '/\\') . '/' . $addr . '.json';
if (!is_file($file)) {
    fwrite(STDERR, "找不到钱包文件: {$addr}.json\n");
    exit(1);
}
$w = json_decode(file_get_contents($file), true);

$rpc = new Rpc($net['rpc_url']);
$chainId = (int) $net['chain_id'];

$nonce    = $rpc->getTransactionCount($w['address']);
$gasPrice = $rpc->gasPrice();
$gas      = $rpc->call('eth_estimateGas', [['from' => $w['address'], 'data' => $INIT]]);
echo "network={$net['label']}  版本=" . ($sponsor ? '代付验签版' : '自付版')
   . "  nonce={$nonce}  gasPrice={$gasPrice}  estGas={$gas}\n";

$tx = new Transaction([
    'nonce'    => Num::decToHex((string) $nonce),
    'gasPrice' => $gasPrice,
    'gas'      => $gas,
    'to'       => '',               // 空 = 合约创建
    'value'    => '0x0',
    'data'     => $INIT,
    'chainId'  => $chainId,
]);
$raw  = $tx->sign(Num::strip0x($w['privateKey']));
$txid = $rpc->sendRawTransaction('0x' . $raw);
echo "txid={$txid}\n{$net['explorer']}/tx/{$txid}\n";

for ($i = 0; $i < 60; $i++) {
    $r = $rpc->getTransactionReceipt($txid);
    if ($r) {
        $okStatus = hexdec($r['status']) === 1;
        echo "status=" . ($okStatus ? 'success' : 'FAILED')
           . "  block=" . hexdec($r['blockNumber']) . "  gasUsed=" . hexdec($r['gasUsed']) . "\n";
        $ca = $r['contractAddress'] ?? '';
        echo "contractAddress={$ca}\n";
        if ($ca) {
            $code = $rpc->getCode($ca);
            $match = strtolower($code) === strtolower($RUNTIME);
            echo "deployedCode " . ($match ? "== RUNTIME ✓" : "≠ RUNTIME ✗（部署异常）") . "\n";
            echo "\n把这个地址填进 config.php 的 networks.{$netKey}.{$slot}：\n  '{$ca}'\n";
        }
        exit($okStatus ? 0 : 1);
    }
    sleep(2);
}
echo "仍未上链，去浏览器看 {$txid}\n";
