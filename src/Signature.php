<?php

namespace App;

use Elliptic\EC;
use Web3p\EthereumUtil\Util;

/**
 * 以太坊消息签名与验签（personal_sign / EIP-191）。
 *
 * 用途：用钱包证明「我就是这个地址的主人」，不需要账号密码。
 * 网站给你一句话，你用私钥签名；网站从「消息 + 签名」能反推出地址，
 * 对得上就是本人——这就是 Sign-In with Ethereum 的原理。
 *
 * 关键点：以太坊不直接签原文，而是先加一段固定前缀再哈希：
 *     keccak256("\x19Ethereum Signed Message:\n" + 长度 + 消息)
 * 这个前缀保证一个「登录签名」永远不可能被重放成一笔「转账交易」。
 */
class Signature
{
    private EC $ec;
    private Util $util;

    public function __construct()
    {
        $this->ec   = new EC('secp256k1');
        $this->util = new Util();
    }

    /** 用私钥对消息签名，返回 0x + r(32) + s(32) + v(1) */
    public function sign(string $message, string $privateKey): string
    {
        $hash = $this->util->hashPersonalMessage($message); // 加前缀后的 keccak256
        $sig  = $this->ec->keyFromPrivate(Num::strip0x($privateKey))
                         ->sign($hash, ['canonical' => true]);

        $r = str_pad($sig->r->toString(16), 64, '0', STR_PAD_LEFT);
        $s = str_pad($sig->s->toString(16), 64, '0', STR_PAD_LEFT);
        $v = dechex($sig->recoveryParam + 27); // 以太坊里 v 取 27 / 28

        return '0x' . $r . $s . $v;
    }

    /** 从「消息 + 签名」反推出签名者地址（不需要知道公钥） */
    public function recover(string $message, string $signature): string
    {
        $hash = $this->util->hashPersonalMessage($message);
        $sig  = Num::strip0x($signature);

        $r = substr($sig, 0, 64);
        $s = substr($sig, 64, 64);
        $v = hexdec(substr($sig, 128, 2));
        if ($v >= 27) {
            $v -= 27; // 还原成 recoveryParam 0/1
        }

        $pub = $this->util->recoverPublicKey($hash, '0x' . $r, '0x' . $s, $v);
        return Wallet::toChecksumAddress($this->util->publicKeyToAddress($pub));
    }

    /** 验签：签名是否确实出自 claimedAddress */
    public function verify(string $message, string $signature, string $claimedAddress): bool
    {
        return strtolower(Num::strip0x($this->recover($message, $signature)))
             === strtolower(Num::strip0x($claimedAddress));
    }
}
