<?php
// 所有脚本的统一入口：加载依赖 + 关掉无关的弃用提示。
//
// web3p/ethereum-tx 在 PHP 8.x 下会刷一堆 ArrayAccess 的 Deprecated 提示，
// 只是库没跟上新语法，和功能、安全都无关，这里静音，让输出干净。
error_reporting(E_ALL & ~E_DEPRECATED);

require __DIR__ . '/vendor/autoload.php';

bcscale(0);
