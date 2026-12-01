<?php

namespace App;

use kornrunner\Keccak;

/**
 * ERC20 代币：余额、小数位、转账 calldata、事件 topic。
 *
 * 这里故意手写 ABI 编码，而不是用现成的 Contract 抽象，就是为了让你看清链上调用
 * 到底长什么样：
 *   - 调用合约 = 往合约地址发一段 data
 *   - data = 函数选择器(4 字节) + 每个参数补齐成 32 字节
 *   - 函数选择器 = keccak256("函数签名") 的前 4 字节
 */
class Erc20
{
    public function __construct(private Rpc $rpc, private string $token) {}

    /** 函数选择器：keccak256(签名) 前 4 字节（8 个 hex 字符） */
    private static function selector(string $sig): string
    {
        return substr(Keccak::hash($sig, 256), 0, 8);
    }

    /** 把地址/数字补齐成 32 字节（64 个 hex 字符）的参数 */
    private static function pad(string $hex): string
    {
        return str_pad(Num::strip0x($hex), 64, '0', STR_PAD_LEFT);
    }

    /** 小数位，比如 18：面值 1 个 = 链上 10^18 */
    public function decimals(): int
    {
        return (int) hexdec($this->rpc->ethCall($this->token, '0x' . self::selector('decimals()')));
    }

    /** 代币符号，如 "LINK" */
    public function symbol(): string
    {
        $ret = $this->rpc->ethCall($this->token, '0x' . self::selector('symbol()'));
        return self::decodeString($ret);
    }

    /** 某地址的代币余额，返回原始整数字符串（未除 decimals） */
    public function balanceOf(string $owner): string
    {
        $data = '0x' . self::selector('balanceOf(address)') . self::pad($owner);
        return Num::hexToDec($this->rpc->ethCall($this->token, $data));
    }

    /**
     * 构造 transfer(to, amount) 的 calldata，拿去发交易就能转账。
     * @param string $amountRaw 原始整数（已乘过 decimals）
     */
    public function transferData(string $to, string $amountRaw): string
    {
        return '0x' . self::selector('transfer(address,uint256)')
            . self::pad($to)
            . self::pad(Num::strip0x(Num::decToHex($amountRaw)));
    }

    /** 合约地址 */
    public function address(): string
    {
        return $this->token;
    }

    // ---- 事件 ----

    /**
     * 事件的 topic0（事件的「身份证」）= keccak256(事件签名)。
     * 例：eventTopic('Transfer(address,address,uint256)')
     *   = 0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef
     */
    public static function eventTopic(string $signature): string
    {
        return '0x' . Keccak::hash($signature, 256);
    }

    /** Transfer(address,address,uint256) 事件的 topic0 */
    public static function transferTopic(): string
    {
        return self::eventTopic('Transfer(address,address,uint256)');
    }

    /** 把 32 字节的 topic 还原成 20 字节地址（前面都是 0） */
    public static function topicToAddress(string $topic): string
    {
        return Wallet::toChecksumAddress('0x' . substr(Num::strip0x($topic), 24));
    }

    /** 解析合约返回的动态 string（offset + length + 数据） */
    private static function decodeString(string $hex): string
    {
        $hex = Num::strip0x($hex);
        if (strlen($hex) < 128) {
            return '';
        }
        // 第 2 个 32 字节是长度，之后是内容
        $len = (int) hexdec(substr($hex, 64, 64));
        $data = substr($hex, 128, $len * 2);
        return hex2bin($data) ?: '';
    }
}
