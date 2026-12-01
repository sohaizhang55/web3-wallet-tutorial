<?php
// 全局配置。默认跑在测试网，拿测试币不花真钱，流程和主网一模一样。
//
// 所有 EVM 链（ETH、BSC、Polygon…）的地址、签名、JSON-RPC、ERC20 都通用，
// 换链 = 在 networks 里加一项；代码不用改。同一把私钥在每条 EVM 链上都是同一个地址。
// 别把主网加进来用这套明文私钥的玩具钱包碰真钱。

return [
    // 前端没选网络时用哪个
    'default_network' => 'sepolia',

    'networks' => [

        'sepolia' => [
            'label'         => 'Sepolia',                // 显示名
            'chain'         => 'Ethereum 测试网',
            // 节点 JSON-RPC 地址。公共节点，不用注册 key。
            'rpc_url'       => 'https://ethereum-sepolia-rpc.publicnode.com',
            // WebSocket 地址：eth_subscribe（实时推送）只能走 ws，不能走 http。
            // 这个会发给前端（浏览器自己连 ws 才能实时收），因为是公共节点、不带 key 所以无妨；
            // 若节点带 API key，就不能这样暴露，要用后端代理。
            'ws_url'        => 'wss://ethereum-sepolia-rpc.publicnode.com',
            // 链 ID，签名时带上防跨链重放。ETH 主网 = 1
            'chain_id'      => 11155111,
            'native_symbol' => 'ETH',                    // 原生币（付 gas 的币）
            'explorer'      => 'https://sepolia.etherscan.io',
            'faucet'        => 'https://www.alchemy.com/faucets/ethereum-sepolia',
            // 示例 ERC20：测试版 LINK（18 位小数），上面的水龙头能领
            'demo_erc20'    => '0x779877A7B0D9E8603169DdbD7836e478b4624789',
            'demo_symbol'   => 'LINK',
            // Logs（eth_getLogs）：默认回溯多少个块 / 最多回溯多少（节点对 eth_getLogs 有范围限制）
            // ETH 约 12 秒一个块：5000 块 ≈ 17 小时
            'lookback'      => 5000,
            'max_lookback'  => 50000,
        ],

        'bsc-testnet' => [
            'label'         => 'BSC Testnet',
            'chain'         => 'BNB Smart Chain 测试网',
            'rpc_url'       => 'https://bsc-testnet-rpc.publicnode.com',
            'ws_url'        => 'wss://bsc-testnet-rpc.publicnode.com',
            'chain_id'      => 97,                       // BSC 主网 = 56
            'native_symbol' => 'tBNB',
            'explorer'      => 'https://testnet.bscscan.com',
            'faucet'        => 'https://faucet.zalalena.com/bsc',
            // BEP-20 就是 ERC20 标准；Chainlink 水龙头在 BSC 测试网也发 LINK
            'demo_erc20'    => '0x84b9B910527Ad5C03A9Ca831909E21e236EA7b06',
            'demo_symbol'   => 'LINK',
            // BSC 出块快得多（测试网实测约 0.45 秒）：20000 块 ≈ 2.5 小时；
            // 这个公共节点 eth_getLogs 超过 50000 块会拒绝
            'lookback'      => 20000,
            'max_lookback'  => 40000,
        ],
    ],

    // 生成的钱包（含明文私钥）存这里，已在 .gitignore 里。所有网络共用：同一地址到处可用
    'wallet_dir' => __DIR__ . '/wallets',
];
