<?php

namespace app\common\service;

use think\facade\Db;

/**
 * 在线更新服务（远程版本检查、更新SQL执行）
 */
class UpdateService
{
    /**
     * 更新服务器API地址
     */
    const UPDATE_API = 'https://www.zzwws.cn/api.php?q=V免签易支付版';

    /**
     * 更新包下载域名白名单后缀（update_url必须为该域名的https地址，防止被诱导下载恶意包）
     */
    const UPDATE_HOST_SUFFIX = 'zzwws.cn';

    /**
     * 获取远程更新信息并校验（JSON结构、版本号格式）
     * @return array ['version'=>'', 'info'=>'', 'update_url'=>'', 'hash'=>'', 'update_time'=>'']
     * @throws \Exception 获取失败或数据异常时抛出，消息可直接用于用户提示
     */
    public static function getUpdateInfo()
    {
        $arr = json_decode(get_curl(self::UPDATE_API), true);
        if (!is_array($arr) || empty($arr['version']) || empty($arr['update_url'])) {
            throw new \Exception('获取更新信息失败');
        }
        // 版本号只允许数字与点（后面会拼进临时文件名，防止路径穿越）
        if (!preg_match('/^[\d.]+$/', $arr['version'])) {
            throw new \Exception('更新信息版本号异常');
        }
        return $arr;
    }

    /**
     * 执行更新包中的update.sql（按版本号注释行分段，仅执行大于当前版本的分段；执行后删除文件避免残留被重复执行）
     * TODO 更新过程无自动回滚，覆盖式更新建议先手动备份代码与数据库
     * @param string $version 当前本地版本号
     * @return void
     */
    public static function execUpdateSql($version)
    {
        $sqlFile = root_path() . 'update.sql';
        if (!is_file($sqlFile)) {
            return;
        }
        $sql = file_get_contents($sqlFile);
        $update_sql = false;
        foreach (explode("\n", trim(str_replace(["\r\n", "\r"], "\n", $sql))) as $v) {
            $v = trim($v);
            if ($v === '') {
                continue;
            }
            // 版本分段行：整行为版本号注释时切换执行开关，跨分段时旧分段会被关闭，避免重复执行
            if (preg_match('/^\/\*([\d.]+)\*\/$/', $v, $match)) {
                $update_sql = version_compare($match[1], $version, '>');
                continue;
            }
            if ($update_sql) {
                try {
                    Db::query($v);
                } catch (\Exception $e) {
                    // 单条SQL失败不中断更新（可能为重复执行等可容错场景），记录日志便于排查
                    add_log('在线更新SQL执行失败：' . $e->getMessage());
                }
            }
        }
        unlink($sqlFile);
    }

    /**
     * 读取本地版本号（version文件内容去除v/V前缀与空白，文件缺失时按0处理）
     * @return string
     */
    public static function localVersion()
    {
        $file = root_path() . 'version';
        $ver = is_file($file) ? file_get_contents($file) : '0';
        return str_replace(['v', 'V'], '', trim($ver));
    }

    /**
     * 获取数据库版本
     * @return string
     */
    public static function mysqlVersion()
    {
        $mysql = cache('zz_version');
        if(!$mysql){
            $mysql = Db::query('select version() as version');
            $mysql = $mysql[0]['version'];
            $mysql = empty($mysql) ? '未知' : $mysql;
            cache('zz_version',$mysql);
        }
        return $mysql;
    }

	/**
     * 获取最近7天的时间
	 * @param int $date 指定时间，时间戳
     */
    public static function getDay($date = 0)
    {
		if($date){
			$time = $date;
		}else{
			$time = time();
		}
        $arr = [];
        $week_day_num = date('w', $time);
        // 当前是周日的情况
        if ($week_day_num == 0 || $date) {
            $sdate = strtotime("-6 day", $time);
        } else {
            $sdate = strtotime("-" . ($week_day_num - 1) . " day", $time);
        }
        for($i = -1;$i < 6;$i++){
            $arr[] = date('Y-m-d',strtotime("+".($i+1)." day", $sdate));
        }
        return $arr;
    }
}
