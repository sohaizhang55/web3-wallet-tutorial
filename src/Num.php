<?php

namespace App;

/**
 * 大数与单位换算。
 *
 * 以太坊上的金额是 256 位整数，远超过 PHP 的 int，所以全程用字符串 + gmp/bcmath，
 * 绝不能用 (int) 或浮点，否则大额会算错。
 *
 *   最小单位（wei / 代币的原始整数） ←→ 人类可读（ether / 代币面值）
 *   ETH 有 18 位小数：1 ETH = 10^18 wei
 */
class Num
{
    /** 去掉 0x 前缀 */
    public static function strip0x(string $s): string
    {
        return (strlen($s) >= 2 && substr($s, 0, 2) === '0x') ? substr($s, 2) : $s;
    }

    /** 16 进制（可带 0x） -> 10 进制字符串 */
    public static function hexToDec(string $hex): string
    {
        $hex = self::strip0x($hex);
        if ($hex === '' ) {
            return '0';
        }
        return gmp_strval(gmp_init($hex, 16), 10);
    }

    /** 10 进制字符串 -> 16 进制（带 0x） */
    public static function decToHex(string $dec): string
    {
        return '0x' . gmp_strval(gmp_init($dec, 10), 16);
    }

    /** 原始整数 -> 人类可读，如 wei -> ether（decimals=18） */
    public static function fromUnits(string $raw, int $decimals): string
    {
        $s = bcdiv($raw, bcpow('10', (string) $decimals), $decimals);
        // 去掉末尾多余的 0 和小数点，好看一些
        if (strpos($s, '.') !== false) {
            $s = rtrim(rtrim($s, '0'), '.');
        }
        return $s;
    }

    /** 人类可读 -> 原始整数，如 "0.5" ether -> "500000000000000000" wei */
    public static function toUnits(string $human, int $decimals): string
    {
        return bcmul($human, bcpow('10', (string) $decimals), 0);
    }
}
