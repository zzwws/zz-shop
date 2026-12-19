<?php

namespace app\common\support;

/**
 * 上传文件 MIME 判定（不依赖 fileinfo 扩展）
 *
 * 背景：框架的 think\File::getMime() 直接调用 finfo_open/finfo_file，服务器缺少
 * fileinfo 扩展时会致命错误；同时 think-filesystem 依赖的 flysystem 也强制要求该扩展。
 * 这里改为：图片用 getimagesize 读文件头（PHP 内核自带，不依赖 GD 与 fileinfo），
 * 其余按扩展名映射常见 MIME。结果仅用于上传记录展示与图片识别，
 * 安全边界始终是 UploadService 的扩展名白名单，绝不采信客户端声明的类型。
 */
final class FileMime
{
    /** 常见上传扩展名到 MIME 的映射（未命中统一按二进制流处理） */
    private const MAP = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'bmp' => 'image/bmp',
        'ico' => 'image/x-icon',
        'icon' => 'image/x-icon',
        'svg' => 'image/svg+xml',
        'mp3' => 'audio/mpeg',
        'mp4' => 'video/mp4',
        'pdf' => 'application/pdf',
        'txt' => 'text/plain',
        'csv' => 'text/csv',
        'zip' => 'application/zip',
        'rar' => 'application/vnd.rar',
        '7z' => 'application/x-7z-compressed',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'pem' => 'application/x-pem-file',
        'p12' => 'application/x-pkcs12',
    ];

    /**
     * 判定文件 MIME
     * @param string $path 文件绝对路径（上传临时文件或已落盘文件）
     * @param string $extension 文件扩展名（可带点，大小写不敏感）
     * @return string MIME 类型；不是合法图片且扩展名未登记时返回 application/octet-stream
     */
    public static function detect(string $path, string $extension): string
    {
        // 图片以文件头为准：扩展名可以伪造，getimagesize 只识别真实图片结构
        $image = @getimagesize($path);
        if (is_array($image) && !empty($image['mime'])) {
            return (string)$image['mime'];
        }
        $ext = strtolower(ltrim($extension, '.'));
        return self::MAP[$ext] ?? 'application/octet-stream';
    }

    /**
     * 判断是否为图片类型（决定是否执行压缩等图片处理）
     * @param string $mime MIME 类型
     * @return bool
     */
    public static function isImage(string $mime): bool
    {
        return stripos($mime, 'image/') === 0;
    }
}
