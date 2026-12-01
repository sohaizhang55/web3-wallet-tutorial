<?php

namespace App;

use Elliptic\EC;
use BN\BN;

/**
 * HD 钱包：BIP39 助记词 + BIP32 / BIP44 派生。
 *
 * 一句助记词 → 一颗种子 → 一棵密钥树，能派生出无数个地址，
 * 备份只要记住那 12 个单词。交易所、硬件钱包、MetaMask 都是这套。
 *
 *   熵(随机) --BIP39--> 助记词 --PBKDF2--> 种子 --BIP32--> 主密钥 --派生路径--> 子密钥 → 地址
 *   以太坊标准路径：m/44'/60'/0'/0/{index}   （index 从 0 递增就是第 1、2、3… 个地址）
 *
 * 这里全程手写，不用重型 HD 库，为的是看清每一步到底算了什么；
 * 产出的地址和标准钱包完全一致（用公认测试向量验证过）。
 */
class Hd
{
    private EC $ec;
    /** @var string[] BIP39 英文词表，2048 个 */
    private array $words;

    public function __construct()
    {
        $this->ec = new EC('secp256k1');
        $this->words = file(__DIR__ . '/../data/english.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    }

    /** 生成一句新助记词（默认 12 词 = 128 位熵；256 位 → 24 词） */
    public function generateMnemonic(int $strengthBits = 128): string
    {
        return $this->entropyToMnemonic(random_bytes(intdiv($strengthBits, 8)));
    }

    /**
     * 熵 → 助记词：在熵后面接上 SHA256 校验位，凑成 11 的倍数位，每 11 位查一个词。
     * 校验位让「随便编 12 个单词」几乎不可能通过校验，能挡住手抄错误。
     */
    public function entropyToMnemonic(string $entropy): string
    {
        $entBits = strlen($entropy) * 8;
        $csBits  = intdiv($entBits, 32); // 校验位数：每 32 位熵配 1 位

        $bits = '';
        foreach (str_split($entropy) as $b) {
            $bits .= str_pad(decbin(ord($b)), 8, '0', STR_PAD_LEFT);
        }
        // 校验位 = SHA256(熵) 的前 csBits 位
        $hashFirstByte = ord(hash('sha256', $entropy, true)[0]);
        $bits .= substr(str_pad(decbin($hashFirstByte), 8, '0', STR_PAD_LEFT), 0, $csBits);

        $words = [];
        foreach (str_split($bits, 11) as $chunk) {
            $words[] = $this->words[bindec($chunk)];
        }
        return implode(' ', $words);
    }

    /** 助记词 → 种子：PBKDF2-HMAC-SHA512，2048 轮，盐 = "mnemonic" + 可选口令 */
    public function mnemonicToSeed(string $mnemonic, string $passphrase = ''): string
    {
        return hash_pbkdf2('sha512', $mnemonic, 'mnemonic' . $passphrase, 2048, 64, true);
    }

    /**
     * 按 BIP44 路径 m/44'/60'/0'/0/{index} 派生出第 index 个以太坊账户。
     * 同一句助记词、不同 index，就是钱包里「账户 1、账户 2…」。
     */
    public function deriveEth(string $mnemonic, int $index = 0, string $passphrase = ''): Wallet
    {
        $seed = $this->mnemonicToSeed($mnemonic, $passphrase);

        // 主密钥：HMAC-SHA512(key="Bitcoin seed", data=种子)，前 32 字节私钥，后 32 字节链码
        $I     = hash_hmac('sha512', $seed, 'Bitcoin seed', true);
        $key   = substr($I, 0, 32);
        $chain = substr($I, 32, 32);

        // 沿路径逐层派生；带 ' 的是硬化索引（+ 0x80000000）
        $H = 0x80000000;
        foreach ([44 + $H, 60 + $H, 0 + $H, 0, $index] as $i) {
            [$key, $chain] = $this->ckdPriv($key, $chain, $i);
        }
        return Wallet::fromPrivateKey(bin2hex($key));
    }

    /**
     * BIP32 子私钥派生（CKDpriv）。
     * 硬化索引用父私钥参与，普通索引用父公钥参与。
     */
    private function ckdPriv(string $key, string $chain, int $index): array
    {
        $ser32 = pack('N', $index); // 4 字节大端的 index
        if ($index >= 0x80000000) {
            $data = "\x00" . $key . $ser32;                       // 硬化：0x00 || 父私钥 || index
        } else {
            $data = hex2bin($this->compressedPub($key)) . $ser32; // 普通：父压缩公钥 || index
        }

        $I  = hash_hmac('sha512', $data, $chain, true);
        $IL = substr($I, 0, 32);
        $IR = substr($I, 32, 32);

        // 子私钥 = (IL + 父私钥) mod n
        $child = (new BN(bin2hex($IL), 16))
            ->add(new BN(bin2hex($key), 16))
            ->umod($this->ec->n);
        $childHex = str_pad($child->toString(16), 64, '0', STR_PAD_LEFT);

        return [hex2bin($childHex), $IR]; // 新私钥、新链码
    }

    /** 私钥 → 压缩公钥（33 字节 hex），普通派生要用 */
    private function compressedPub(string $key): string
    {
        return $this->ec->keyFromPrivate(bin2hex($key))->getPublic(true, 'hex');
    }
}
