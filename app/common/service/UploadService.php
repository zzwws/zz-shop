<?php

namespace app\common\service;

use app\common\support\FileMime;
use app\common\support\LocalStorage;

class UploadService
{
    /**
     * 上传文件（基于think\file\UploadedFile与原生文件落盘，不使用$_FILES）
     * 数据统一存通用相对路径（storage/开头，不含各云保存路径前缀），更换域名/切换存储无需改动已存数据
     * TODO 云端删除失败时需保留上传记录并重试，避免对象与记录不一致。
     * @param string $folder 文件目录，默认为common
     * @param bool $filename 文件名，默认为MD5文件名，当文件目录为空并且文件名有包含/时，会直接上传到指定文件路径
     * @param int|string $upload_type 存储方式，默认为后台设置的，0为本地存储，1为七牛云oss，2为腾讯云cos，3为阿里云oss
     * @param bool $compress 是否压缩图片，默认为false
     * @return array
     */
    public static function upload($folder = 'common', $filename = '', $upload_type = '', $compress = false)
    {
        $arr = ['code' => 0, 'msg' => '失败'];
        $root = rtrim(public_path(), DIRECTORY_SEPARATOR);

        // 获取上传文件对象（上传出错时框架按错误码抛出异常，在此转为中文提示）
        try {
            $file = request()->file('file');
        } catch (\Exception $e) {
            $errorMap = [
                1 => '上传文件超过了PHP配置文件中upload_max_filesize选项的值',
                2 => '超过了表单max_file_size限制的大小',
                3 => '上传文件部分被上传',
                4 => '没有选择上传文件',
                6 => '没有找到临时文件',
                7 => '文件写入失败',
            ];
            $arr['msg'] = $errorMap[$e->getCode()] ?? '上传失败：' . $e->getMessage();
            return $arr;
        }
        if (!$file) {
            $arr['msg'] = '未上传文件';
            return $arr;
        }

        // 上传验证：扩展名、大小，使用think\Validate的文件规则（fileExt/fileSize操作UploadedFile对象）
        $allowExt = get_setting('upload_allow_ext');
        $allowSize = get_setting('upload_allow_size');
        try {
            validate(['file' => 'fileExt:' . $allowExt], ['file.fileExt' => '选择的文件中包含不支持的格式'])->check(['file' => $file]);
            validate(['file' => 'fileSize:' . $allowSize * 1024 * 1024], ['file.fileSize' => '文件大小不能超过' . $allowSize . 'M'])->check(['file' => $file]);
        } catch (\think\exception\ValidateException $e) {
            $arr['msg'] = $e->getMessage();
            return $arr;
        }

        // 存储方式：未指定时使用后台设置的
        if ($upload_type === '') {
            $upload_type = get_setting('upload_type');
        }
        $save_path = self::savePathByType($upload_type);
        // 兼容历史配置存的完整URL（如LOGO覆盖上传时传入的filename）：转通用相对路径后再处理
        if (preg_match('/^https?:\/\//i', $filename)) {
            $filename = self::normalizePath($filename, $save_path);
        }

        // 文件信息在临时文件可用时提前采集（写入或移动后临时文件即失效）
        $fileExt = '.' . $file->getOriginalExtension();
        // MIME 走原生判定：框架的 getMime() 依赖 fileinfo 扩展，未安装时直接致命错误
        $mime = FileMime::detect($file->getPathname(), $fileExt);
        $fileInfo = [
            'name' => $file->getOriginalName(),
            'mime' => $mime,
            'ext' => ltrim($fileExt, '.'),
        ];
        $imageInfo = self::buildImageInfo($file);

        // 通用相对路径（storage/开头，不含保存路径前缀），本地与云端共用一套结构
        $baseRoute = trim(config('filesystem.disks.public.url'), '/') . '/';
        if ($folder) {
            $baseRoute .= trim($folder, '/') . '/';
        }
        if (strpos($filename, '/') === false) {
            $baseRoute .= date('Ymd') . '/';
        } else if (!$folder) {
            // 覆盖上传：沿用传入路径的目录与文件名（此时目录为空）
            $filename = ltrim($filename, '/');
            $baseRoute = str_replace(strrchr($filename, '/'), '', $filename);
            $filename = strrchr($filename, '/');
        }
        if (!$filename) {
            // 密码学安全随机命名：原md5(time()+mt_rand)可预测，存在竞态覆盖与枚举风险
            $savename = $baseRoute . bin2hex(random_bytes(16)) . $fileExt;
        } else {
            $savename = $baseRoute . (strpos($filename, '.') !== false ? $filename : $filename . $fileExt);
        }

        // 保存路径统一兜底校验：白名单扩展名只校验过上传文件原始名，保存名（覆盖上传等场景）可被拼出.php等
        // 可执行扩展，且含../或反斜杠时本地/云端分支均可能写出目标目录，此处对最终保存名做强制校验
        $saveErr = self::checkSaveName($savename);
        if ($saveErr !== true) {
            $arr['msg'] = $saveErr;
            return $arr;
        }

        // 云端物理key（保存路径前缀+通用相对路径，与历史云端文件结构一致）、本地物理路径
        $ossKey = $save_path ? $save_path . '/' . $savename : $savename;
        // 本地绝对路径：通用相对路径本身即以 storage/ 开头（public 磁盘根），与访问 URL 一一对应
        $localPath = $root . '/' . $savename;

        if ($upload_type == 0) {
            // 本地存储：原生落盘到 public 目录（不再经过 think-filesystem，避免强制 fileinfo 依赖）
            if (!$filename && is_file($localPath)) {
                $arr['msg'] = '文件已存在，请重新上传';
                return $arr;
            }
            // 指定文件名（LOGO/图标等固定路径）时允许覆盖，随机命名时不允许
            if (!LocalStorage::put($file, $localPath, $filename !== '')) {
                $arr['msg'] = '上传失败';
                return $arr;
            }
            if ($compress && FileMime::isImage($mime)) {
                resize_image($root . '/' . $savename);
            }

            // 记录到上传管理表
            self::addRecord($fileInfo, $savename, 0, $imageInfo);
            return ['code' => 1, 'msg' => '上传成功', 'data' => ['url' => $savename, 'full_url' => zz_file_url($savename, 0)]];
        }

        // 云存储：按云端key结构落地本地（与云驱动取用路径一致），上传成功后删除本地临时文件
        if (!$filename && is_file($root . '/' . $ossKey)) {
            $arr['msg'] = '文件已存在，请重新上传';
            return $arr;
        }
        // 云端key最终校验：move无路径规范化，key含穿越段或反斜杠时会写出目标目录（保存路径前缀为后台配置，仍做兜底）
        if (str_contains($ossKey, '..') || str_contains($ossKey, '\\')) {
            $arr['msg'] = '文件保存路径异常';
            return $arr;
        }
        try {
            // UploadedFile::move内部校验上传合法性并移动临时文件
            $file->move(dirname($root . '/' . $ossKey), basename($ossKey));
        } catch (\think\exception\FileException $e) {
            $arr['msg'] = '上传失败';
            return $arr;
        }
        if ($compress && FileMime::isImage($mime)) {
            resize_image($root . '/' . $ossKey);
        }

        // 云存储上传成功后转交对应云驱动（传入云端key，记录与返回值存通用相对路径）
        if ($upload_type == 3) { // 阿里云上传
            return self::aliOss($ossKey, false, $fileInfo, $imageInfo, $savename);
        } else if ($upload_type == 1) { // 七牛云上传
            return self::qnOss($ossKey, false, $fileInfo, $imageInfo, $savename);
        } else if ($upload_type == 2) { // 腾讯云上传
            return self::txCos($ossKey, false, $fileInfo, $imageInfo, $savename);
        }

        return $arr;
    }

    /**
     * 按存储方式获取后台配置的保存路径前缀
     * @param int|string $uploadType 存储方式：1七牛云 2腾讯云 3阿里云，其余返回空串
     * @return string 不带首尾斜杠的目录前缀，未配置时为空串
     */
    public static function savePathByType($uploadType)
    {
        $keyMap = [1 => 'qnoss_save_path', 2 => 'txcos_save_path', 3 => 'alioss_save_path'];
        return isset($keyMap[$uploadType]) ? trim((string)get_setting($keyMap[$uploadType]), '/') : '';
    }

    /**
     * 生成图片信息（宽x高，大小），非图片仅返回大小
     * @param \think\file\UploadedFile $file 上传文件对象
     * @return string
     */
    protected static function buildImageInfo($file)
    {
        $size = $file->getSize() >= 1048576 ? round($file->getSize() / 1048576, 2) . 'MB' : round($file->getSize() / 1024, 1) . 'KB';
        // 以 getimagesize 的文件头识别为准，不调用依赖 fileinfo 的 getMime()
        $img = @getimagesize($file->getPathname());
        if (is_array($img) && !empty($img[0])) {
            return $img[0] . 'x' . $img[1] . '，' . $size;
        }
        return $size;
    }

    /**
     * 记录上传文件信息到上传管理表（失败不影响上传结果）
     * @param array $fileInfo 文件信息 ['name'=>原名, 'mime'=>类型, 'ext'=>后缀]
     * @param string $url 保存地址（通用相对路径）
     * @param int $uploadType 存储位置：0本地，1七牛云，2腾讯云，3阿里云
     * @param string $imageInfo 图片信息
     * @return void
     */
    protected static function addRecord($fileInfo, $url, $uploadType, $imageInfo = '')
    {
        try {
            \app\common\model\SystemUpload::create([
                'uid' => request()->userInfo['id'] ?? 0,
                'upload_type' => intval($uploadType),
                'image_info' => $imageInfo,
                'url' => $url,
                'original_name' => $fileInfo['name'],
                'mime' => $fileInfo['mime'],
                'ext' => $fileInfo['ext'],
            ]);
        } catch (\Exception $e) {
            error_log('system_upload record error: ' . $e->getMessage());
        }
    }

    /**
     * 按文件路径删除上传管理表中的记录（取路径末两段模糊匹配，兼容本地与云地址）
     * @param string $path 文件路径
     * @return void
     */
    protected static function delRecord($path)
    {
        $path = trim($path, '/');
        if ($path === '') {
            return;
        }
        $tail = implode('/', array_slice(explode('/', $path), -2));
        if ($tail) {
            \app\common\model\SystemUpload::where('url', 'like', '%' . $tail)->delete();
        }
    }

    /**
     * 标记上传文件为已使用（添加/编辑页保存含文件字段的业务数据后调用）
     * 未标记的文件视为上传后从未投用，超过保留时长由定时任务（cleanUnused）清理
     * @param string|array $path 文件地址、文件字段值或富文本内容（自动从中提取storage/开头的文件地址，支持传数组批量标记）
     * @return void
     */
    public static function markUsed($path)
    {
        // 扩展名白名单参与地址匹配：只认storage/开头且扩展名合法的地址（顺带排除云访问域名等含storage字样的误命中）
        $extArr = explode(',', (string)get_setting('upload_allow_ext'));
        $extPattern = implode('|', array_map(function ($v) {
            return preg_quote(trim($v), '/');
        }, $extArr));
        if ($extPattern === '') {
            return;
        }
        $texts = is_array($path) ? $path : [$path];
        $urls = [];
        foreach ($texts as $v) {
            // 统一按文本提取：纯路径字段与富文本（img src等）同一套规则，非文件字段提取不到自然跳过
            preg_match_all('/storage\/[\w\-\/]+\.(' . $extPattern . ')/i', (string)$v, $matches);
            foreach ($matches[0] as $url) {
                if (!in_array($url, $urls)) {
                    $urls[] = $url;
                }
            }
        }
        foreach ($urls as $url) {
            // 已使用的无需重复更新，限定status=0减少无效写入
            \app\common\model\SystemUpload::where('url', $url)->where('status', 0)->update(['status' => 1]);
        }
    }

    /**
     * 清理超过指定时长仍未使用的上传文件（定时任务调用：上传后一直未投入使用的属临时/废弃文件）
     * @param int $hours 保留时长（小时），上传超过该时长仍未使用的文件连同记录一并删除
     * @return int 本次清理的文件数
     */
    public static function cleanUnused($hours = 24)
    {
        $rows = \app\common\model\SystemUpload::field('id,url,upload_type')
            ->where('status', 0)
            ->where('create_time', '<', time() - $hours * 3600)
            ->select();
        foreach ($rows as $v) {
            // 复用删除流程：本地/云物理文件与上传记录同步删除
            self::del($v['url'], $v['upload_type']);
        }
        return count($rows);
    }

    /**
     * 最终保存路径校验（防任意路径/任意扩展名写入）
     * 背景：白名单扩展名校验只覆盖上传文件原始名，保存名（覆盖上传场景传入）可被拼出.php等可执行扩展；
     *      含../或反斜杠时本地与云端分支均可能写出目标目录，故对最终保存名强制校验
     * @param string $savename 通用相对路径保存名
     * @return true|string 合法返回true，非法返回可直接提示用户的错误信息
     */
    protected static function checkSaveName($savename)
    {
        // 禁止路径穿越与反斜杠（Windows下反斜杠同为目录分隔符）
        if ($savename === '' || str_contains($savename, '..') || str_contains($savename, '\\')) {
            return '文件保存路径异常';
        }
        // 保存名扩展名必须命中白名单（与上传原始名同一份配置）
        $ext = ltrim(strrchr($savename, '.'), '.');
        $allowExt = array_map('strtolower', explode(',', (string)get_setting('upload_allow_ext')));
        // 即使管理员误配置白名单，也不能将脚本保存到可能由 Web 服务执行的目录。
        $dangerous = ['php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'pht', 'phps', 'asp', 'aspx', 'ashx', 'asmx', 'jsp', 'jspx', 'exe', 'cgi', 'pl', 'sh', 'shtml', 'htaccess'];
        if ($ext === '' || in_array(strtolower($ext), $dangerous, true) || !in_array(strtolower($ext), $allowExt, true)) {
            return '文件保存名称中包含不支持的格式';
        }
        return true;
    }

    /**
     * 任意形式的文件地址转通用相对路径（storage/开头，不含保存路径前缀）
     * 兼容历史数据：完整URL（http开头）、带开头斜杠、云端地址带保存路径前缀
     * @param string $path 文件路径或URL
     * @param string $save_path 当前存储方式配置的保存路径前缀
     * @return string 含穿越段或反斜杠时返回空串（调用方跳过，防按脏路径unlink/move）
     */
    protected static function normalizePath($path, $save_path = '')
    {
        // 去协议与域名（历史数据存过完整URL）
        $path = preg_replace('/^https?:\/\/[^\/]+/i', '', trim((string)$path));
        // 去开头斜杠与保存路径前缀
        $path = ltrim($path, '/');
        if ($save_path && strpos($path, $save_path . '/') === 0) {
            $path = substr($path, strlen($save_path) + 1);
        }
        // 路径穿越防护：本地unlink与云端删除都按本函数结果拼路径，脏路径返回空串由调用方跳过
        if ($path === '' || str_contains($path, '..') || str_contains($path, '\\')) {
            return '';
        }
        return $path;
    }

    /**
     * 删除上传文件（本地文件与云文件同步删除，批量时逐条处理）
     * 云文件按存储方式路由：显式传入 > 按文件地址域名推断 > 后台当前设置
     * @param string|array $path 需要删除的文件路径
     * @param int|string|null $uploadType 文件所属存储方式（0本地 1七牛 2腾讯 3阿里），有记录时建议传入
     * @return array|string 数组为删除结果，字符串为扩展名校验失败提示
     */
    public static function del($path, $uploadType = null)
    {
        $root = rtrim(public_path(), DIRECTORY_SEPARATOR);
        $paths = is_array($path) ? $path : [$path];

        // 扩展名校验：任一不支持则整批拒绝
        foreach ($paths as $v) {
            $fileExt = strrchr($v, '.');
            if (!in_array(ltrim($fileExt, '.'), explode(',', get_setting('upload_allow_ext')))) {
                return '删除的文件中包含不支持的格式';
            }
        }

        $return = null;
        foreach ($paths as $v) {
            // 未指定存储方式时按地址中的访问域名推断（历史完整URL），推断不出再按当前设置
            $type = $uploadType;
            if ($type === null && preg_match('/^https?:\/\/([^\/]+)/i', $v, $match)) {
                $type = self::guessTypeByHost($match[1]);
            }
            if ($type === null) {
                $type = get_setting('upload_type');
            }
            // 统一转通用相对路径后处理，本地物理路径（public + 通用路径）与云端key（保存路径前缀+通用路径）由此拼出
            $rel = self::normalizePath($v, self::savePathByType($type));
            // 路径不合法（含穿越段等）时跳过本地与云端删除，防按脏路径误删文件
            if ($rel === '') {
                continue;
            }
            if (is_file($root . '/' . $rel)) {
                unlink($root . '/' . $rel);
            }
            self::delRecord($rel);
            $return = self::ossDel($rel, $type);
        }
        // 本地存储时ossDel无返回，兜底删除成功
        return $return ?? ['code' => 1, 'msg' => '删除成功'];
    }

    /**
     * 按访问域名推断存储方式（历史完整URL的域名与各云访问域名配置比对）
     * @param string $host 文件地址中的域名
     * @return int|null 匹配的存储方式，匹配不到返回null由调用方回退当前设置
     */
    protected static function guessTypeByHost($host)
    {
        $map = [1 => 'qnoss_domain', 2 => 'txcos_domain', 3 => 'alioss_domain'];
        $host = strtolower($host);
        foreach ($map as $type => $domainKey) {
            $configHost = parse_url((string)get_setting($domainKey), PHP_URL_HOST);
            if ($configHost === null || $configHost === false) {
                // 配置未带协议时parse_url取不到host，补协议再解析
                $configHost = parse_url('https://' . trim((string)get_setting($domainKey)), PHP_URL_HOST);
            }
            if ($configHost && strtolower($configHost) === $host) {
                return $type;
            }
        }
        return null;
    }

    /**
     * 阿里云上传
     * @param string $path 云端key（保存路径前缀+通用相对路径）
     * @param bool $del 是否为删除
     * @param array $fileInfo 文件信息，记录上传管理时使用
     * @param string $imageInfo 图片信息
     * @param string $saveName 通用相对路径，记录与返回值使用（与key剥离保存路径前缀）
     * @return array
     */
    protected static function aliOss($path, $del = false, $fileInfo = [], $imageInfo = '', $saveName = '')
    {
        $data = [
            'alioss_access_key_id' => get_setting('alioss_access_key_id'),
            'alioss_access_key_secret' => get_setting('alioss_access_key_secret'),
            'alioss_endpoint' => get_setting('alioss_endpoint'),
            'alioss_bucket' => get_setting('alioss_bucket'),
            'alioss_domain' => get_setting('alioss_domain'),
        ];
        $filePath = public_path() . $path;
        if ($del) {
            $res = (new \app\common\service\upload\AliOssDriver($data))->del($path);
            if ($res['save']) {
                $arr = ['code' => 1, 'msg' => '删除成功'];
            } else {
                $arr = ['code' => 0, 'msg' => $res['msg']];
            }
        } else {
            $upload = (new \app\common\service\upload\AliOssDriver($data))->save($path, $filePath);
            if ($upload['save']) {
                // 删除本地文件
                if (is_file($filePath)) {
                    unlink($filePath);
                }
                // SDK返回的是bucket原始endpoint地址，配置了访问域名时以访问域名为准
                $url = self::buildDomainUrl('alioss_domain', $path) ?: $upload['url'];
                // 记录与返回值存通用相对路径
                if ($fileInfo) {
                    self::addRecord($fileInfo, $saveName ?: $path, 3, $imageInfo);
                }
                $arr = ['code' => 1, 'msg' => '上传成功', 'data' => ['url' => $saveName ?: $path, 'full_url' => $url]];
            } else {
                $arr = ['code' => 0, 'msg' => $upload['msg']];
            }
        }
        return $arr;
    }

    /**
     * 按访问域名拼接云存储文件URL（阿里云OSS/腾讯COS/七牛共用；SDK返回的是bucket原始地址，配置了访问域名时以它为准）
     * @param string $domainKey 站点配置中访问域名的键名，如alioss_domain、txcos_domain、qnoss_domain
     * @param string $path 云端文件路径，如 storage/common/xxx.jpg 或保存路径前缀/storage/common/xxx.jpg
     * @return string 访问域名未配置时返回空串，由调用方回退SDK返回的原始URL或本地路径
     */
    public static function buildDomainUrl($domainKey, $path)
    {
        $rawDomain = trim(get_setting($domainKey));
        if ($rawDomain === '') {
            return '';
        }
        // 配置要求填写值携带协议，未按约定填写时默认补https兜底
        if (!preg_match('/^https?:\/\//i', $rawDomain)) {
            $rawDomain = 'https://' . $rawDomain;
        }
        return rtrim($rawDomain, '/') . '/' . ltrim($path, '/');
    }

    /**
     * 七牛云上传
     * @param string $path 云端key（保存路径前缀+通用相对路径）
     * @param bool $del 是否为删除
     * @param array $fileInfo 文件信息，记录上传管理时使用
     * @param string $imageInfo 图片信息
     * @param string $saveName 通用相对路径，记录与返回值使用
     * @return array
     */
    protected static function qnOss($path, $del = false, $fileInfo = [], $imageInfo = '', $saveName = '')
    {
        $data = [
            'qnoss_access_key' => get_setting('qnoss_access_key'),
            'qnoss_secret_key' => get_setting('qnoss_secret_key'),
            'qnoss_bucket' => get_setting('qnoss_bucket'),
            'qnoss_domain' => get_setting('qnoss_domain'),
        ];
        $filePath = public_path() . $path;
        if ($del) {
            $res = (new \app\common\service\upload\QiniuDriver($data))->del($path);
            if ($res['save']) {
                $arr = ['code' => 1, 'msg' => '删除成功'];
            } else {
                $arr = ['code' => 0, 'msg' => $res['msg']];
            }
        } else {
            $upload = (new \app\common\service\upload\QiniuDriver($data))->save($path, $filePath);
            if ($upload['save']) {
                // 删除本地文件
                if (is_file($filePath)) {
                    unlink($filePath);
                }
                // SDK按配置域名拼接返回，仍以访问域名设置为准（未配置时回退SDK地址）
                $url = self::buildDomainUrl('qnoss_domain', $path) ?: $upload['url'];
                if ($fileInfo) {
                    self::addRecord($fileInfo, $saveName ?: $path, 1, $imageInfo);
                }
                $arr = ['code' => 1, 'msg' => '上传成功', 'data' => ['url' => $saveName ?: $path, 'full_url' => $url]];
            } else {
                $arr = ['code' => 0, 'msg' => $upload['msg']];
            }
        }
        return $arr;
    }

    /**
     * 腾讯云上传
     * @param string $path 云端key（保存路径前缀+通用相对路径）
     * @param bool $del 是否为删除
     * @param array $fileInfo 文件信息，记录上传管理时使用
     * @param string $imageInfo 图片信息
     * @param string $saveName 通用相对路径，记录与返回值使用
     * @return array
     */
    protected static function txCos($path, $del = false, $fileInfo = [], $imageInfo = '', $saveName = '')
    {
        $data = [
            'txcos_secret_id' => get_setting('txcos_secret_id'),
            'txcos_secret_key' => get_setting('txcos_secret_key'),
            'txcos_region' => get_setting('txcos_region'),
            'tecos_bucket' => get_setting('tecos_bucket'),
        ];
        $filePath = public_path() . $path;
        if ($del) {
            $res = (new \app\common\service\upload\TencentCosDriver($data))->del($path);
            if ($res['save']) {
                $arr = ['code' => 1, 'msg' => '删除成功'];
            } else {
                $arr = ['code' => 0, 'msg' => $res['msg']];
            }
        } else {
            $upload = (new \app\common\service\upload\TencentCosDriver($data))->save($path, $filePath);
            if ($upload['save']) {
                // 删除本地文件
                if (is_file($filePath)) {
                    unlink($filePath);
                }
                // SDK返回的是bucket原始地址，配置了访问域名时以访问域名为准
                $url = self::buildDomainUrl('txcos_domain', $path) ?: $upload['url'];
                if ($fileInfo) {
                    self::addRecord($fileInfo, $saveName ?: $path, 2, $imageInfo);
                }
                $arr = ['code' => 1, 'msg' => '上传成功', 'data' => ['url' => $saveName ?: $path, 'full_url' => $url]];
            } else {
                $arr = ['code' => 0, 'msg' => $upload['msg']];
            }
        }
        return $arr;
    }

    /**
     * 对象存储删除文件（按指定存储方式补保存路径前缀并路由对应云驱动）
     * @param string $path 通用相对路径，如 storage/common/xxx.jpg
     * @param int|string|null $uploadType 存储方式，默认取后台当前设置
     * @return array|null 非云存储方式时无返回
     */
    protected static function ossDel($path, $uploadType = null)
    {
        if ($uploadType === null) {
            $uploadType = get_setting('upload_type');
        }
        $save_path = self::savePathByType($uploadType);
        // 云驱动要求key不带开头斜杠
        $key = ltrim($save_path ? $save_path . '/' . $path : $path, '/');
        if ($uploadType == 3) {
            return self::aliOss($key, true);
        } else if ($uploadType == 1) {
            return self::qnOss($key, true);
        } else if ($uploadType == 2) {
            return self::txCos($key, true);
        }
    }
}
