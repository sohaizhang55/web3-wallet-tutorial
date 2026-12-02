<?php

namespace App;

use Elliptic\EC;
use kornrunner\Keccak;

/**
 * EIP-7702：让一个普通账户（EOA）临时挂上某个合约的代码。
 *
 * 做法分两层签名：
 *   1. authorization（授权元组）：账户签「把我的地址指向合约 X」
 *        = sign( keccak256( 0x05 ‖ rlp([chainId, 合约地址, nonce]) ) )
 *      上链后，eth_getCode(该地址) 会变成 0xef0100<合约地址> —— 这就是「委托标志」。
 *      把合约地址签成 0x000…000 就是撤销委托。
 *   2. type-4 交易（0x04，SetCode 交易）：携带一个或多个 authorization，正常广播。
 *      交易的发送方（出 gas 的人）和授权的账户可以是不同的人 —— 这就是「代付 gas」。
 *
 * 本类只负责「签授权」和「拼 + 签 type-4 交易」，RLP 在 Rlp，keccak / secp256k1 复用现成库。
 */
class Eip7702
{
    private const MAGIC = "\x05";          // 授权签名的域分隔前缀
    private const TX_TYPE = "\x04";         // SetCode 交易类型
    public const EMPTY_DELEGATE = '0x0000000000000000000000000000000000000000'; // 撤销委托用

    private EC $ec;

    public function __construct()
    {
        $this->ec = new EC('secp256k1');
    }

    /**
     * 签一个 authorization。
     *
     * @param int    $nonce 授权账户的 nonce。注意：
     *   - 如果授权账户自己也是这笔交易的发送方（自付 gas），交易会先把它的 nonce +1，
     *     所以这里要填「当前 nonce + 1」。
     *   - 如果由别人代付（授权账户不是发送方），填「当前 nonce」。
     * @return array 已编码好、可直接放进交易的 6 元组字段 + 给前端看的明文
     */
    public function signAuthorization(int $chainId, string $contract, int $nonce, string $privHex): array
    {
        $rlp  = Rlp::encode([
            Rlp::intToBytes((string) $chainId),
            Rlp::raw($contract),                 // 20 字节地址
            Rlp::intToBytes((string) $nonce),
        ]);
        $hash = Keccak::hash(self::MAGIC . $rlp, 256); // 32 字节哈希（hex）
        [$r, $s, $yParity] = $this->ecsign($hash, $privHex);

        return [
            'chainId' => $chainId,
            'address' => $contract,
            'nonce'   => $nonce,
            'yParity' => $yParity,
            'r'       => $r,
            's'       => $s,
        ];
    }

    /** 授权元组 → RLP 列表项 [chainId, address, nonce, yParity, r, s] */
    private function authToRlp(array $a): array
    {
        return [
            Rlp::intToBytes((string) $a['chainId']),
            Rlp::raw($a['address']),
            Rlp::intToBytes((string) $a['nonce']),
            Rlp::intToBytes((string) $a['yParity']),
            Rlp::hexToBytes($a['r']),
            Rlp::hexToBytes($a['s']),
        ];
    }

    /**
     * 拼一笔 type-4 交易并用发送方私钥签名。
     *
     * @param array  $fields nonce/maxPriorityFee/maxFee/gas/to/value/data 均为 16 进制字符串
     * @param array  $authList signAuthorization() 的返回值组成的数组
     * @return array{raw:string, hash:string, unsignedHex:string}
     */
    public function buildSetCodeTx(int $chainId, array $fields, array $authList, string $senderPrivHex): array
    {
        $auths = array_map([$this, 'authToRlp'], $authList);

        // 待签内容：0x04 ‖ rlp([chainId, nonce, maxPriority, maxFee, gas, to, value, data, accessList, authList])
        $payload = [
            Rlp::intToBytes((string) $chainId),
            Rlp::hexToBytes($fields['nonce']),
            Rlp::hexToBytes($fields['maxPriorityFee']),
            Rlp::hexToBytes($fields['maxFee']),
            Rlp::hexToBytes($fields['gas']),
            Rlp::raw($fields['to']),
            Rlp::hexToBytes($fields['value']),
            Rlp::raw($fields['data'] === '0x' ? '' : $fields['data']),
            [],          // access_list 留空
            $auths,
        ];

        $unsigned = self::TX_TYPE . Rlp::encode($payload);
        $sigHash  = Keccak::hash($unsigned, 256);
        [$r, $s, $yParity] = $this->ecsign($sigHash, $senderPrivHex);

        // 加上签名三元组再编码一次，就是能广播的原始交易
        $signedPayload = array_merge($payload, [
            Rlp::intToBytes((string) $yParity),
            Rlp::hexToBytes($r),
            Rlp::hexToBytes($s),
        ]);
        $raw = self::TX_TYPE . Rlp::encode($signedPayload);

        return [
            'raw'         => '0x' . bin2hex($raw),
            'hash'        => '0x' . Keccak::hash($raw, 256), // 交易哈希 = keccak(原始交易字节)
            'unsignedHex' => '0x' . bin2hex($unsigned),
        ];
    }

    /**
     * 对一个 32 字节摘要(hex) 做 secp256k1 签名，返回适合 ecrecover 用的 [r, s, v]。
     * 代付 gas 时：账户 A 用这个签「调用清单摘要」，执行器在链上 ecrecover 验签。
     * v = 27 / 28（ecrecover 预编译的约定，不是 7702 授权里的 0/1 yParity）。
     */
    public function signDigest(string $digestHex, string $privHex): array
    {
        [$r, $s, $yParity] = $this->ecsign($digestHex, $privHex);
        return ['r' => '0x' . $r, 's' => '0x' . $s, 'v' => 27 + $yParity];
    }

    /** 对一个 32 字节哈希(hex) 做 secp256k1 签名，返回 [r, s, yParity] */
    private function ecsign(string $hashHex, string $privHex): array
    {
        $sig = $this->ec->keyFromPrivate(Num::strip0x($privHex))->sign($hashHex, ['canonical' => true]);
        return [
            str_pad($sig->r->toString(16), 64, '0', STR_PAD_LEFT),
            str_pad($sig->s->toString(16), 64, '0', STR_PAD_LEFT),
            $sig->recoveryParam, // 0 / 1，就是 yParity
        ];
    }
}
