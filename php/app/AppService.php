<?php
declare (strict_types = 1);

namespace app;

use think\Service;
use think\facade\Config;

/**
 * 应用服务类
 */
class AppService extends Service
{
    public function register()
    {
        // 服务注册
    }

    public function boot()
    {
        Config::set(['default' => 'redis'], 'queue');
    }
}
