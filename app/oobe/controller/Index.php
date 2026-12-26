<?php
namespace app\oobe\controller;

use app\common\service\InstallService;
use think\App;
use think\exception\HttpResponseException;
use think\Response;

/**
 * OOBE 安装向导控制器
 * 页面与接口都不依赖数据库，数据库配置由安装向导写入 .env 后生效。
 */
class Index
{
    protected App $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    public function index(): Response
    {
        if (InstallService::isInstalled()) {
            return redirect('/');
        }

        $token = (string) session('__token__');
        if ($token === '') {
            $token = token();
        }

        $checks = InstallService::checkRequirements();
        $requirementsOk = true;
        foreach ($checks as $check) {
            if (!empty($check['required']) && empty($check['ok'])) {
                $requirementsOk = false;
            }
        }

        return view('index/index', [
            'token'           => $token,
            'checks'          => $checks,
            'requirementsOk'  => $requirementsOk,
            'defaultSiteUrl'  => htmlspecialchars((string) request()->domain(), ENT_QUOTES, 'UTF-8'),
            'isHttps'         => (bool) request()->isSsl(),
        ]);
    }

    public function testDb(): Response
    {
        $this->verifyToken();
        try {
            $info = (new InstallService())->testDatabase((array) request()->post());
            return json(['code' => 0, 'msg' => '连接成功', 'data' => $info]);
        } catch (\Throwable $e) {
            return json(['code' => 1, 'msg' => $e->getMessage(), 'data' => null]);
        }
    }

    public function install(): Response
    {
        $this->verifyToken();
        try {
            $result = (new InstallService())->install((array) request()->post());
            return json(['code' => 0, 'msg' => '安装完成', 'data' => $result]);
        } catch (\Throwable $e) {
            return json(['code' => 1, 'msg' => $e->getMessage(), 'data' => null]);
        }
    }

    private function verifyToken(): void
    {
        $sessionToken = (string) session('__token__');
        $given = (string) (request()->header('X-CSRF-TOKEN') ?: request()->post('__token__', ''));
        if ($sessionToken === '' || $given === '' || !hash_equals($sessionToken, $given)) {
            throw new HttpResponseException(json(['code' => 419, 'msg' => '页面已过期，请刷新后重试', 'data' => null]));
        }
    }
}
