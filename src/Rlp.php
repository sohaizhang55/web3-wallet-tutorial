<?php

namespace App;

/**
 * 极简 RLP 编码器（以太坊所有交易的底层编码）。
 *
 * RLP 只做一件事：把「字节串」和「嵌套列表」压成一串字节。规则就两条：
 *   - 单个字节串：短的加一个长度前缀，长的加「长度的长度」前缀
 *   - 列表：把成员各自编码后接起来，再整体加一个列表前缀
 *
 * 关键细节：整数一律用「最小大端字节」表示，去掉前导 0，而 0 本身编码成空串。
 * 这点必须和节点完全一致，差一个字节签名就对不上。
 *
 * 这里只实现编码（发交易够用），不实现解码。叶子节点统一传「二进制字符串」。
 */
class Rlp
{
    /** @param string|array $x 二进制字符串，或（可嵌套的）数组 */
    public static function encode($x): string
    {
        if (is_array($x)) {
            $out = '';
            foreach ($x as $item) {
                $out .= self::encode($item);
            }
            return self::wrap($out, 0xc0); // 列表前缀
        }
        // 单字节且 < 0x80：就是它自己
        if (strlen($x) === 1 && ord($x[0]) < 0x80) {
            return $x;
        }
        return self::wrap($x, 0x80); // 字节串前缀
    }

    /** 加长度前缀：短串(<56) 用一个字节；长串用「长度的长度」 */
    private static function wrap(string $s, int $offset): string
    {
        $len = strlen($s);
        if ($len < 56) {
            return chr($offset + $len) . $s;
        }
        $lenBytes = self::intToBytes((string) $len);
        return chr($offset + 55 + strlen($lenBytes)) . $lenBytes . $s;
    }

    /** 十进制字符串 → 最小大端字节；0 → 空串（RLP 对整数的要求） */
    public static function intToBytes(string $dec): string
    {
        $hex = gmp_strval(gmp_init($dec, 10), 16);
        if ($hex === '0') {
            return '';
        }
        if (strlen($hex) % 2) {
            $hex = '0' . $hex;
        }
        return hex2bin($hex);
    }

    /** 16 进制数量（可带 0x）→ 最小大端字节（nonce、gas、value、r、s 等标量用） */
    public static function hexToBytes(string $hex): string
    {
        $hex = Num::strip0x($hex);
        return self::intToBytes($hex === '' ? '0' : gmp_strval(gmp_init($hex, 16), 10));
    }

    /** 定长字节串（地址、哈希），原样保留，不去前导 0 */
    public static function raw(string $hex): string
    {
        return hex2bin(Num::strip0x($hex));
    }
}
