<?php

namespace App;

use GuzzleHttp\Client;

/**
 * 极简 JSON-RPC 客户端：和以太坊节点对话只有这一个入口。
 *
 * 不管是查余额、读事件还是发交易，底层都是往节点 POST 一个
 * {"jsonrpc":"2.0","method":"...","params":[...]}。这里把这层显式写出来，
 * 方便对照以太坊官方的 JSON-RPC 文档，而不是藏在某个 SDK 的回调里。
 */
class Rpc
{
    private Client $http;
    private int $id = 0;

    public function __construct(private string $url)
    {
        $this->http = new Client(['timeout' => 20]);
    }

    /** 发一次 JSON-RPC 调用，返回 result；节点报错就抛异常 */
    public function call(string $method, array $params = [])
    {
        $resp = $this->http->post($this->url, [
            'json' => [
                'jsonrpc' => '2.0',
                'id'      => ++$this->id,
                'method'  => $method,
                'params'  => $params,
            ],
        ]);

        $body = json_decode((string) $resp->getBody(), true);

        if (isset($body['error'])) {
            throw new \RuntimeException(
                "RPC {$method} 失败: " . json_encode($body['error'], JSON_UNESCAPED_UNICODE)
            );
        }
        return $body['result'] ?? null;
    }

    // ---- 下面是几个最常用调用的封装，名字就是以太坊 RPC 方法名 ----

    /** 当前区块高度 */
    public function blockNumber(): int
    {
        return hexdec($this->call('eth_blockNumber'));
    }

    /** 某地址的原生币（ETH）余额，单位 wei，返回 16 进制 */
    public function getBalance(string $addr): string
    {
        return $this->call('eth_getBalance', [$addr, 'latest']);
    }

    /** 某地址已发出的交易数，用作下一笔交易的 nonce（含未上链的 pending） */
    public function getTransactionCount(string $addr): int
    {
        return hexdec($this->call('eth_getTransactionCount', [$addr, 'pending']));
    }

    /** 当前建议 gas 价格，返回 16 进制 wei */
    public function gasPrice(): string
    {
        return $this->call('eth_gasPrice');
    }

    /** 只读地调用合约（不花 gas、不上链），比如查余额、查 decimals */
    public function ethCall(string $to, string $data): string
    {
        return $this->call('eth_call', [['to' => $to, 'data' => $data], 'latest']);
    }

    /** 估算一笔交易要烧多少 gas */
    public function estimateGas(string $from, string $to, string $value, string $data): string
    {
        return $this->call('eth_estimateGas', [[
            'from'  => $from,
            'to'    => $to,
            'value' => $value,
            'data'  => $data,
        ]]);
    }

    /** 按条件拉事件日志：合约地址 + topics + 区块范围 */
    public function getLogs(array $filter): array
    {
        return $this->call('eth_getLogs', [$filter]);
    }

    /** 广播一笔签好名的原始交易，返回交易哈希 */
    public function sendRawTransaction(string $raw): string
    {
        return $this->call('eth_sendRawTransaction', [$raw]);
    }

    /** 查交易回执，null 表示还没上链 */
    public function getTransactionReceipt(string $txid)
    {
        return $this->call('eth_getTransactionReceipt', [$txid]);
    }

    /**
     * 某地址的代码。普通 EOA 是 '0x'；合约是字节码；
     * EIP-7702 委托后是 '0xef0100' + 20 字节目标合约地址（委托标志）。
     */
    public function getCode(string $addr): string
    {
        return $this->call('eth_getCode', [$addr, 'latest']);
    }

    /** 读某地址某个存储槽（代付执行器用它存防重放 nonce，槽位 0） */
    public function getStorageAt(string $addr, string $slotHex): string
    {
        return $this->call('eth_getStorageAt', [$addr, $slotHex, 'latest']);
    }
}
