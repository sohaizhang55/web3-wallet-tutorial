# web3-wallet-tutorial

EVM 钱包基础的最小可运行教程，**全程跑在测试网**（内置 Ethereum Sepolia 和 BSC Testnet，页面上随时切换），不花真钱：

1. **创建钱包** —— 本地离线生成密钥对和地址
2. **查余额** —— 原生币（ETH / BNB）和 ERC20 代币
3. **Logs** —— 用 `eth_getLogs` 按合约（token）和 topic0~3 过滤事件日志，认得的事件（Transfer / Approval）顺手解码
4. **转账** —— 用自己的私钥本地签名、广播，转出自己钱包里的币
5. **HD 钱包** —— 一句助记词（BIP39）按 BIP44 路径派生出任意多个地址
6. **签名登录** —— personal_sign 签名 + 验签，用钱包证明身份（Sign-In with Ethereum）

从一个真实 PHP 项目里把这条链上交互的主干抽出来，去掉业务，只保留能对照「以太坊 JSON-RPC」文档逐行看懂的核心实现。

> ⚠ **仅用于测试网学习**。钱包私钥是明文存本地文件的，别放真钱、别提交私钥。
> 本教程只涉及操作**你自己持有私钥**的钱包，不包含任何动用他人授权资金的内容。

## 技术栈

和链交互本质上就是对节点发 JSON-RPC，所以 RPC 这层是自己写的一个薄客户端（`src/Rpc.php`），
签名和密钥用成熟的库：

| 库 | 作用 |
|---|---|
| `simplito/elliptic-php` | secp256k1 密钥对 |
| `web3p/ethereum-util` | 私钥 → 公钥 → 地址 |
| `kornrunner/keccak` | keccak256（地址、函数选择器、事件签名都要用） |
| `web3p/ethereum-tx` | 交易的组装与签名 |
| `guzzlehttp/guzzle` | 发 HTTP（JSON-RPC） |

## 准备

```bash
composer install
```

需要 PHP 8.1+ ，扩展 `gmp`、`bcmath`、`curl`，以及 Python 3.8+（只用标准库）。
网页版通过 `php-cgi` 跑 PHP，它读的 php.ini 可能和命令行 `php` 不是同一个；`python server.py` 启动时会自检，缺扩展会直接告诉你该改哪个 php.ini。

## 跑起来

网页操作台，每个功能一页。Python 标准库做 host + 路由（不用 pip 装任何东西），
`/api/*` 由 `php-cgi` 执行 `web/api.php`，链上逻辑全部在 `src/` 的 PHP 里：

```bash
python server.py                 # 打开 http://127.0.0.1:8000
python server.py --port 9000
# 找不到 php-cgi 时：PHP_CGI=/path/to/php-cgi python server.py
```

| 路由 | 页面 |
|---|---|
| `/` | 总览 |
| `/create` | 创建钱包 |
| `/balance` | 查余额 |
| `/logs` | Logs |
| `/send` | 转账 |
| `/hd` | HD 钱包 |
| `/sign` | 签名登录 |
| `/api/<action>` | JSON 接口（转给 `web/api.php?action=<action>`） |

建议的顺序：

1. **创建钱包**（离线，立刻有结果），地址/私钥存到 `wallets/<地址>.json`
2. 去水龙头把测试币领到这个地址：首页最上方列出了每个网络的水龙头（地址来自 `config.php` 的 `faucet`）。
   同一个地址在所有网络通用，用哪条链就去哪条链领
3. **查余额**
4. **转账**：转原生币（ETH / tBNB），或勾选转 LINK
5. **Logs**：点「转入当前钱包」快捷填写，查收款方收到的 LINK 转入（新钱包为空很正常，先转一笔再看）

**HD 钱包**和**签名登录**和上面相对独立，随时可以试。

## 每一步对应的链上动作

| 功能 | 核心 RPC / 计算 | 说明 |
|---|---|---|
| 创建钱包 | 本地 secp256k1 + keccak256 | 地址 = 公钥哈希取后 20 字节，不连链 |
| 查余额 | `eth_getBalance` / `eth_call balanceOf` | 原生币读账户；代币读合约 |
| Logs | `eth_getLogs` | 按合约地址 + topics 过滤日志；topic0 = keccak256(事件签名)，topic1~3 = indexed 参数 |
| 转账 | `eth_getTransactionCount` / `eth_gasPrice` / `eth_estimateGas` / `eth_sendRawTransaction` | 本地签名后广播，私钥不出本地 |
| HD 钱包 | BIP39 助记词 + BIP32/44 派生 | 全本地计算，不连链；派生结果和 MetaMask 一致 |
| 签名登录 | personal_sign + ecrecover | 签名/验签全本地；证明身份不花 gas、不上链 |

## 代码结构

```
config.php        网络列表：每条链的 RPC、链 ID、原生币、浏览器、水龙头、示例代币（加链只改这里）
bootstrap.php     加载依赖
src/
  Rpc.php         JSON-RPC 客户端（所有链上读写的唯一出口）
  Wallet.php      建钱包、私钥推地址、EIP-55 校验和
  Erc20.php       ERC20 的 ABI 编码：balanceOf / transfer / 事件 topic
  Signer.php      组装并签名交易、广播
  Hd.php          HD 钱包：BIP39 助记词 + BIP32/44 派生（手写，不用重型 HD 库）
  Signature.php   personal_sign 签名与验签
  Num.php         大数与单位换算（wei ↔ ether），全程字符串不走浮点
data/
  english.txt     BIP39 官方英文词表（2048 词）
server.py         网页版 host + 路由（Python 标准库）
web/
  layout.html     页面外壳（标题、导航、钱包选择条）
  pages/          每个功能一个页面片段 + 它自己的 JS
  static/         共享的 app.css / app.js
  api.php         JSON 接口，复用 src/
wallets/          生成的钱包（含明文私钥 / 助记词，已被 git 忽略）
```

## 多链：为什么 ETH 和 BSC 能共用一套代码

所有 EVM 链的地址推导（secp256k1 + keccak256）、HD 派生路径、JSON-RPC 接口、ERC20/BEP-20 编码、
EIP-155 签名都一样，所以：

- **同一把私钥 / 助记词在每条 EVM 链上都是同一个地址**，`wallets/` 所有网络共用
- 签名里带了 `chain_id`，在一条链上签的交易拿到另一条链上广播是无效的（防重放）
- 真正不同的只有配置：RPC、链 ID、原生币名、浏览器、水龙头、示例代币

几个 BSC 和 ETH 实际表现上的差异，已经体现在配置里：

| | Sepolia | BSC Testnet |
|---|---|---|
| chain_id | 11155111 | 97 |
| 原生币 | ETH | tBNB |
| 出块 | ≈ 12 秒 | 不到 1 秒（实测 ≈ 0.45 秒） |
| Logs 默认回溯 | 5000 块 ≈ 17 小时 | 20000 块 ≈ 2.5 小时 |
| `eth_getLogs` 范围上限 | 50000 | 40000（该公共节点超过 50000 会拒绝） |

**加一条链**：在 `config.php` 的 `networks` 里照着加一项（Polygon、Arbitrum、Base 等同理），代码不用改，
页面下拉框会自动出现。主网涉及真钱，别用这套明文私钥的玩具钱包。
