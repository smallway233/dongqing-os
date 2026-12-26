<?php
// OOBE 安装向导中间件：只需要会话（保存 CSRF Token），不依赖数据库
return [
    \think\middleware\SessionInit::class,
];
