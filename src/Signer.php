<?php

namespace App;

use Web3p\EthereumTx\Transaction;

/**
 * 发交易 = 本地用私钥签名 + 把签好名的原始交易丢给节点广播。
 *
 * 重点：私钥全程只在本地用于签名，不会发给节点，节点也不需要它。
 * 一笔交易要素：
 *   nonce    —— 这个地址发出的第几笔，必须连续，防重放
 *   gasPrice —— 每单位 gas 出价
 *   gas      —— gas 上限
 *   to/value —— 收款地址 / 转多少原生币(wei)
 *   data     —— 纯转 ETH 是空；调用合约（如 ERC20 转账）是 ABI 编码的 calldata
 *   chainId  —— 链 ID，签名纳入，防止同一笔在别的链上被重放
 */
class Signer
{
    public function __construct(private Rpc $rpc, private int $chainId) {}

    /**
     * 发一笔交易，返回交易哈希（txid）。
     *
     * @param string $fromPriv 发送方私钥（谁签名谁就是 from，只能是你自己的钱包）
     * @param string $from     发送方地址（用来查 nonce / 估 gas）
     * @param string $to       接收地址：转 ETH 时是对方；调合约时是合约地址
     * @param string $valueWei 转的原生币数量(wei, 0x..)，调合约不带币就填 '0x0'
     * @param string $data     calldata：纯转 ETH 填 '0x'
     */
    public function send(string $fromPriv, string $from, string $to, string $valueWei, string $data = '0x'): string
    {
        $nonce    = $this->rpc->getTransactionCount($from);
        $gasPrice = $this->rpc->gasPrice();
        $gas      = $this->rpc->estimateGas($from, $to, $valueWei, $data);

        // 组装交易（各字段都是 16 进制）
        $tx = new Transaction([
            'nonce'    => Num::decToHex((string) $nonce),
            'gasPrice' => $gasPrice,
            'gas'      => $gas,
            'to'       => $to,
            'value'    => $valueWei,
            'data'     => $data,
            'chainId'  => $this->chainId,
        ]);

        // 本地签名：sign() 要私钥(不带 0x)，返回不带 0x 的原始交易
        $raw = $tx->sign(Num::strip0x($fromPriv));

        // 广播
        return $this->rpc->sendRawTransaction('0x' . $raw);
    }
}
