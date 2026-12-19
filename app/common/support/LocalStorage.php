<?php

namespace app\common\support;

use think\File;

/**
 * 本地上传文件写入（替代 think-filesystem 的 public 磁盘）
 *
 * 背景：think-filesystem 依赖 league/flysystem 系列，强制要求 fileinfo 扩展，
 * 部分服务器无法安装该扩展，导致 composer 安装失败甚至上传不可用。
 * 这里只用 PHP 原生文件操作完成同样的"建目录 + 落盘"：think\file\UploadedFile::move
 * 内部走 move_uploaded_file（由 SAPI 校验上传合法性），不触发 finfo、不加载 flysystem。
 *
 * 约定：调用方已完成扩展名白名单与路径穿越校验，目标路径由系统生成；
 * 本类只负责写入与不覆盖保护，不做任何格式判断。
 */
final class LocalStorage
{
    /**
     * 把上传文件写入目标绝对路径
     * @param File $file 上传文件对象（UploadedFile 为其子类）
     * @param string $target 目标绝对路径（含文件名）
     * @param bool $overwrite 是否允许覆盖同名文件：随机命名上传传 false（防竞态读到半截文件），
     *                        站点图标/头像等按固定路径替换传 true（与替换前 think-filesystem 行为一致）
     * @return bool 写入成功返回 true；目录不可建、目标已存在（且不允许覆盖）或移动失败返回 false
     */
    public static function put(File $file, string $target, bool $overwrite = false): bool
    {
        $directory = dirname($target);
        // 显式建目录：UploadedFile::move 内部也会 mkdir，这里提前失败以便给出明确结果
        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            return false;
        }
        // 随机命名上传必须不覆盖：覆盖会让并发下载读到半截文件，由调用方提示重新上传
        if (!$overwrite && file_exists($target)) {
            return false;
        }
        try {
            // UploadedFile::move 对真实上传走 move_uploaded_file；测试模式走 rename
            $file->move($directory, basename($target));
        } catch (\Throwable $e) {
            return false;
        }
        return is_file($target);
    }
}
