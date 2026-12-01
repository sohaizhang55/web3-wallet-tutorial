<?php

namespace App;

use Elliptic\EC;
use Web3p\EthereumUtil\Util;
use kornrunner\Keccak;

/**
 * 钱包 = 一对 secp256k1 密钥 + 从公钥推出来的地址。
 *
 * 关键点：建钱包是纯本地离线计算，不连节点、不连链，也没有「注册」这一步。
 * 地址只是公钥的 keccak256 哈希取后 20 字节，所以同一个私钥在任何以太坊网络上
 * 都是同一个地址。
 *
 *   私钥(随机 32 字节) --EC--> 公钥 --keccak256 取后20字节--> 地址
 */
class Wallet
{
    public string $privateKey; // 64 位 16 进制，不带 0x
    public string $address;    // 0x... EIP-55 校验和格式

    private function __construct(string $priv, string $addr)
    {
        $this->privateKey = $priv;
        $this->address    = $addr;
    }

    /** 随机生成一个新钱包 */
    public static function create(): self
    {
        // genKeyPair() 内部用安全随机数生成私钥
        $priv = (new EC('secp256k1'))->genKeyPair()->getPrivate('hex');
        $priv = str_pad($priv, 64, '0', STR_PAD_LEFT); // 不足 64 位左边补 0
        return self::fromPrivateKey($priv);
    }

    /** 用已有私钥还原钱包（私钥就是全部，谁有私钥谁就是钱包主人） */
    public static function fromPrivateKey(string $priv): self
    {
        $priv = Num::strip0x($priv);
        $util = new Util();
        // 私钥 -> 公钥 -> 地址
        $address = $util->publicKeyToAddress($util->privateKeyToPublicKey($priv));
        return new self($priv, self::toChecksumAddress($address));
    }

    /**
     * EIP-55 校验和地址：按地址自身的哈希，把一部分字母改成大写。
     * 地址本身大小写不敏感，但带校验和后手抄错一位就能被钱包发现。
     */
    public static function toChecksumAddress(string $address): string
    {
        $addr = strtolower(Num::strip0x($address));
        $hash = Keccak::hash($addr, 256);
        $ret  = '0x';
        for ($i = 0; $i < 40; $i++) {
            // 对应位的 hash 十六进制 >= 8 就大写
            $ret .= (hexdec($hash[$i]) >= 8) ? strtoupper($addr[$i]) : $addr[$i];
        }
        return $ret;
    }
}
