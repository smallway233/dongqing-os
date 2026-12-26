<?php
use think\facade\Route;

// OOBE 安装向导
Route::get('/', 'Index/index');
Route::post('/test-db', 'Index/testDb');
Route::post('/install', 'Index/install');
