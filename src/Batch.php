<?php

namespace App;

use kornrunner\Keccak;

/**
 * EIP-7702 批量执行器：一段极简、手写的 EVM 字节码合约。
 *
 * 用途：一个普通账户（EOA）用 7702 把自己的代码委托到这个执行器，然后「调用自己」
 * （to = 自己）并带上一段 calldata，账户就会依次替你去调好几个合约 —— 一笔交易做多件事、
 * 要么全成功要么全回滚。这和「查 code 变成委托标志」那页的区别是：那页只「挂代码、看标志」，
 * 这里是真的「让账户跑委托代码」。委托目标是不是安全，从这一步才开始要命。
 *
 * 安全自检：execute 第一条指令就是 require(msg.sender == address(this))。
 *   - 7702 自付 gas 时：你给自己发交易，msg.sender = 你 = address(this)，通过。
 *   - 别人直接调用这个部署出来的合约：msg.sender ≠ address(this)，直接 revert。
 *     所以这个执行器只能被「挂了它的账户，由账户自己」驱动，捡不走别人的东西。
 *
 * ── calldata 布局（故意不用 ABI，手写字节码才好读；真钱包多用标准 execute(Call[])）──
 *   [0..1]   N        uint16，调用条数
 *   之后 N 条，每条：
 *     [to:20]         目标地址
 *     [value:32]      转多少原生币(wei)，从本账户余额里出
 *     [L:2]           data 字节数
 *     [data:L]        calldata（转原生币就空；调合约就是 ABI 编码，如 ERC20 的 transfer(...)）
 *
 * ── 运行时反汇编（asm 见项目说明；这段就是上链后 eth_getCode 指向的代码）──
 *   CALLER ADDRESS EQ ok JUMPI / REVERT          // 只有账户自己能驱动
 *   N = calldataload(0) >> 240                    // 读条数
 *   i=0; cursor=2
 *   loop: 若 i>=N 跳 end
 *     to    = calldataload(cursor) >> 96 ; cursor+=20
 *     value = calldataload(cursor)       ; cursor+=32
 *     L     = calldataload(cursor) >> 240; cursor+=2
 *     calldatacopy(0xc0, cursor, L)      ; cursor+=L
 *     ok = call(gas, to, value, 0xc0, L, 0, 0)
 *     若 !ok 跳 fail(REVERT)
 *     i++ ; 回 loop
 *   end: STOP      fail: REVERT
 *
 * 要重新部署（如换到 Sepolia）：用 scripts/deploy_batch.php，它发一笔 data = Batch::INIT
 * 的「合约创建」交易，把回执里的 contractAddress 填回 config.php 的 batch_executor。
 */
class Batch
{
    /** 构造字节码（合约创建交易的 data）：把 RUNTIME 拷进去并返回 */
    public const INIT = '0x6100a18061000d6000396000f3'
        . '33301461000c5760006000fd5b60003560f01c600052600060205260026040525b600051602051101561009f'
        . '576040513560601c606052601460405101604052604051356080526020604051016040526040513560f01c60'
        . 'a05260026040510160405260a05160405160c03760a051604051016040526000600060a05160c06080516060'
        . '515af11561009957600160205101602052610020565b60006000fd5b00';

    /** 部署后 eth_getCode 应该等于这个（运行时字节码），用来自检部署是否正确 */
    public const RUNTIME = '0x33301461000c5760006000fd5b60003560f01c600052600060205260026040525b60'
        . '0051602051101561009f576040513560601c606052601460405101604052604051356080526020604051016040'
        . '526040513560f01c60a05260026040510160405260a05160405160c03760a051604051016040526000600060a0'
        . '5160c06080516060515af11561009957600160205101602052610020565b60006000fd5b00';

    /**
     * 把若干笔调用打包成上面那套 calldata。
     *
     * @param array $calls 每项 ['to'=>'0x..地址', 'value'=>'wei 十进制字符串', 'data'=>'0x..（可空）']
     * @return string 打包好的 calldata（0x 开头 hex）
     */
    public static function packCalls(array $calls): string
    {
        $n = count($calls);
        if ($n < 1 || $n > 0xffff) {
            throw new \InvalidArgumentException("调用条数要在 1~65535 之间，现在是 {$n}");
        }
        $out = str_pad(dechex($n), 4, '0', STR_PAD_LEFT); // N: uint16

        foreach ($calls as $i => $c) {
            $to = Num::strip0x((string) ($c['to'] ?? ''));
            if (!preg_match('/^[0-9a-fA-F]{40}$/', $to)) {
                throw new \InvalidArgumentException("第 {$i} 笔 to 地址不对: {$c['to']}");
            }

            $valWei = (string) ($c['value'] ?? '0');
            $valHex = gmp_strval(gmp_init($valWei === '' ? '0' : $valWei, 10), 16);
            $valHex = str_pad($valHex, 64, '0', STR_PAD_LEFT); // value: uint256

            $data = Num::strip0x((string) ($c['data'] ?? ''));
            if (strlen($data) % 2 !== 0 || ($data !== '' && !ctype_xdigit($data))) {
                throw new \InvalidArgumentException("第 {$i} 笔 data 不是合法 hex");
            }
            $len = strlen($data) / 2;
            if ($len > 0xffff) {
                throw new \InvalidArgumentException("第 {$i} 笔 data 太长（上限 65535 字节）");
            }
            $lenHex = str_pad(dechex($len), 4, '0', STR_PAD_LEFT); // L: uint16

            $out .= strtolower($to) . $valHex . $lenHex . strtolower($data);
        }
        return '0x' . $out;
    }

    // ───────────────────────── 代付 gas 版（验签执行器）─────────────────────────
    //
    // 自付版靠 require(msg.sender==address(this))，代付时 msg.sender 是出 gas 的 B、不是账户 A，
    // 会直接 revert。所以代付版改成：账户 A 对「调用清单」签名，执行器在链上 ecrecover 验出
    // 签名者 == 本账户(A) 才执行，并用一个 storage nonce 防重放（否则 B 能拿 A 的签名反复重放）。
    //
    // ── 外层交易 data 布局 ──  [r:32][s:32][v:32][nonce:32][callsBlob...]
    // ── A 签的摘要 ──  D = keccak256( chainid(32) ‖ nonce(32) ‖ keccak256(callsBlob)(32) )
    //    执行器 ecrecover(D, v, r, s) 必须 == address(this)；storage[0] 存「下一个可用 nonce」。
    // 重新部署用 scripts/deploy_batch.php --sponsor。

    /** 代付版构造字节码（合约创建交易的 data） */
    public const SPONSOR_INIT = '0x6100fb8061000d6000396000f360803603608060c0376080360360c020604052466000526060356020526060600020608052604035'
        . '60a05260003560c05260203560e052602060806080608060015afa156100f3576080513014156100f35760005460603514156100f35760016060350160005560803560f01c6000'
        . '52600060205260826040525b60005160205110156100f9576040513560601c6060526014604051016040526040513560805260206040510160405260405135'
        . '60f01c60a05260026040510160405260a05160405160c03760a051604051016040526000600060a05160c06080516060515af1156100f35760016020510160205261007a565b60006000fd5b00';

    /** 代付版部署后 eth_getCode 应该等于这个（运行时字节码） */
    public const SPONSOR_RUNTIME = '0x60803603608060c0376080360360c020604052466000526060356020526060'
        . '60002060805260403560a05260003560c05260203560e052602060806080608060015afa156100f3576080513014'
        . '156100f35760005460603514156100f35760016060350160005560803560f01c600052600060205260826040525b'
        . '60005160205110156100f9576040513560601c606052601460405101604052604051356080526020604051016040'
        . '526040513560f01c60a05260026040510160405260a05160405160c03760a051604051016040526000600060a051'
        . '60c06080516060515af1156100f35760016020510160205261007a565b60006000fd5b00';

    /**
     * 算「账户 A 要签的摘要」D = keccak256(chainid ‖ nonce ‖ keccak256(callsBlob))。
     * 必须和执行器里算的一模一样，签出来才验得过。
     */
    public static function digest(int $chainId, int $nonce, string $callsBlobHex): string
    {
        $blob = Num::strip0x($callsBlobHex);
        $ch   = Keccak::hash(hex2bin($blob), 256);
        $pre  = str_pad(dechex($chainId), 64, '0', STR_PAD_LEFT)
              . str_pad(dechex($nonce),   64, '0', STR_PAD_LEFT)
              . $ch;
        return '0x' . Keccak::hash(hex2bin($pre), 256);
    }

    /** 拼代付交易的 data：r | s | v(32) | nonce(32) | callsBlob */
    public static function packSponsored(string $rHex, string $sHex, int $v, int $nonce, string $callsBlobHex): string
    {
        return '0x'
            . str_pad(Num::strip0x($rHex), 64, '0', STR_PAD_LEFT)
            . str_pad(Num::strip0x($sHex), 64, '0', STR_PAD_LEFT)
            . str_pad(dechex($v), 64, '0', STR_PAD_LEFT)
            . str_pad(dechex($nonce), 64, '0', STR_PAD_LEFT)
            . Num::strip0x($callsBlobHex);
    }
}
