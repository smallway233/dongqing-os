<?php
namespace app\middleware;

use app\common\service\InstallService;
use think\Request;
use think\Response;

/**
 * OOBE 安装向导守卫：
 *   - 未安装（缺少 .env 或其中没有数据库配置）时，除 /oobe 与静态资源外的请求全部跳转到安装向导
 *   - 已安装后禁止再次访问 /oobe
 */
class Oobe
{
    public function handle(Request $request, \Closure $next): Response
    {
        $rawPath = trim((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), '/');
        $pathinfo = trim((string) $request->pathinfo(), '/');
        $isOobe = $this->isOobePath($rawPath) || $this->isOobePath($pathinfo);
        $installed = InstallService::isInstalled();

        if (!$installed) {
            if ($isOobe || $this->isAsset($rawPath) || $this->isAsset($pathinfo)) {
                return $next($request);
            }
            if ($request->isAjax() || str_contains((string) $request->header('accept'), 'json')) {
                return json(['code' => 503, 'msg' => '站点尚未安装，请先完成安装向导', 'data' => ['redirect' => '/oobe']]);
            }
            return redirect('/oobe');
        }

        if ($isOobe) {
            return redirect('/');
        }
        return $next($request);
    }

    private function isOobePath(string $path): bool
    {
        return $path === 'oobe' || str_starts_with($path, 'oobe/');
    }

    private function isAsset(string $path): bool
    {
        return $path === 'favicon.ico'
            || str_starts_with($path, 'static/');
    }
}
