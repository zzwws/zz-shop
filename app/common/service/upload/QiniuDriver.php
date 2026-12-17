<?php

namespace app\common\service\upload;

use Qiniu\Auth;
use Qiniu\Config;
use Qiniu\Storage\BucketManager;
use Qiniu\Storage\UploadManager;

class QiniuDriver
{
    private $auth;
    private $bucket;
    private $domain;

    /** 使用当前配置创建认证对象，防止常驻进程沿用旧配置。 */
    public function __construct(array $config)
    {
        $this->auth = new Auth($config['qnoss_access_key'], $config['qnoss_secret_key']);
        $this->bucket = $config['qnoss_bucket'];
        $this->domain = $config['qnoss_domain'];
    }

    /** 上传本地文件并保留七牛驱动原有结果格式。 */
    public function save($objectName, $filePath)
    {
        $token = $this->auth->uploadToken($this->bucket);
        [$result, $error] = (new UploadManager())->putFile($token, $objectName, $filePath);
        return $error !== null
            ? ['save' => false, 'msg' => '保存失败']
            : ['save' => true, 'msg' => '上传成功', 'url' => $this->domain . '/' . $result['key']];
    }

    /** 删除指定对象，按七牛 SDK 错误对象判断结果。 */
    public function del($filePath)
    {
        [, $error] = (new BucketManager($this->auth, new Config()))->delete($this->bucket, $filePath);
        return $error !== null
            ? ['save' => false, 'msg' => '删除失败']
            : ['save' => true, 'msg' => '删除成功'];
    }
}
