<?php

namespace app\common\service;

use think\file\UploadedFile;

/**
 * 文件卡密存储：交付文件（压缩包/文档等）存站点根目录 storage/cardfile/（非 public，
 * Web 服务器直接访问不到），买家付款后经 /api/order/file 鉴权下载。
 * 不走 UploadService：那是"生成公开访问地址"的体系，不适合付款后交付的内容。
 */
class ShopCardFileService
{
    /** 存储根目录（相对站点根目录） */
    private const BASE_DIR = 'storage' . DIRECTORY_SEPARATOR . 'cardfile';

    /** 单文件大小上限跟随"网站设置-上传配置"的 upload_allow_size（MB） */

    /**
     * 存储根目录（自动创建）
     * @return string 绝对路径
     */
    public static function dir(): string
    {
        $dir = root_path() . self::BASE_DIR;
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('创建文件卡存储目录失败：' . $dir);
        }
        return $dir;
    }

    /**
     * 保存上传的交付文件（随机名落盘，原始名仅作下载时交付名）
     * @param UploadedFile $file 上传文件对象
     * @return array ['path'=>相对cardfile目录路径, 'name'=>原始名, 'size'=>字节]
     * @throws \DomainException 校验失败（文案可直接展示）
     */
    public static function store(UploadedFile $file): array
    {
        if (!$file->isValid()) {
            throw new \DomainException('文件上传不完整，请检查 PHP 上传大小限制后重试');
        }
        $name = trim((string)$file->getOriginalName());
        $ext = strtolower($file->getOriginalExtension());
        // 扩展名与大小跟随站点上传配置：管理员在"网站设置-上传配置"一处管控全部上传入口
        $allowExt = array_filter(array_map(static fn ($value) => strtolower(trim($value)), explode(',', (string)get_setting('upload_allow_ext'))));
        if (!in_array($ext, $allowExt, true)) {
            throw new \DomainException('「' . $name . '」的文件格式不在允许范围内，可在网站设置-上传配置中调整');
        }
        $allowSize = max(1, min(20, intval(get_setting('upload_allow_size')) ?: 20));
        $size = intval($file->getSize());
        if ($size <= 0 || $size > $allowSize * 1048576) {
            throw new \DomainException('文件不能为空且不得超过 ' . $allowSize . 'MB');
        }
        // 交付名清洗：去掉路径分隔与控制字符，防下载响应头注入，正斜杠外的字符原样保留
        $name = preg_replace('/[\r\n\t\x00-\x1f\\\\\/]+/', '_', mb_substr($name, 0, 255));
        if ($name === '' || $name === '_') {
            $name = 'cardfile.' . $ext;
        }
        // 按日期分目录 + 随机名落盘：路径系统内部生成，不采信用户输入
        $subDir = date('Ymd');
        if (!is_dir(self::dir() . DIRECTORY_SEPARATOR . $subDir) && !mkdir(self::dir() . DIRECTORY_SEPARATOR . $subDir, 0755, true) && !is_dir(self::dir() . DIRECTORY_SEPARATOR . $subDir)) {
            throw new \RuntimeException('创建日期目录失败');
        }
        // 不保留原始扩展名，防止服务器配置错误时将交付文件当作脚本执行。
        $saveName = bin2hex(random_bytes(16)) . '.bin';
        $file->move(self::dir() . DIRECTORY_SEPARATOR . $subDir, $saveName);
        return [
            'path' => $subDir . '/' . $saveName,
            'name' => $name,
            'size' => $size,
        ];
    }

    /**
     * 相对路径转绝对路径（仅用于流式下载，不在公开目录内）
     * @param string $path 相对 cardfile 目录的存储路径
     * @return string
     */
    public static function absolute(string $path): string
    {
        if (!preg_match('~^[0-9]{8}/[a-f0-9]{32}\.bin$~D', $path)) {
            throw new \InvalidArgumentException('文件卡存储路径无效');
        }
        return self::dir() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
    }

    /**
     * 删除交付文件（连同空的日期目录一起清理；文件不存在时静默）
     * @param string $path 相对 cardfile 目录的存储路径
     * @return void
     */
    public static function remove(string $path): void
    {
        $absolute = self::absolute($path);
        if (is_file($absolute)) {
            @unlink($absolute);
        }
        $dir = dirname($absolute);
        // 空的日期目录顺手清掉，避免长期运行后目录堆积
        if (is_dir($dir) && scandir($dir) === ['.', '..']) {
            @rmdir($dir);
        }
    }
}
