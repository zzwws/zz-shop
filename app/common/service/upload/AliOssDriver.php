<?php

namespace app\common\service\upload;

use OSS\Core\OssException;
use OSS\OssClient;

class AliOssDriver
{
    private $client;
    private $bucket;

    /** 按当前配置创建客户端，避免常驻进程复用过期凭据。 */
    public function __construct(array $config)
    {
        $this->bucket = $config['alioss_bucket'];
        $this->client = new OssClient($config['alioss_access_key_id'], $config['alioss_access_key_secret'], $config['alioss_endpoint']);
    }

    /** 上传指定本地文件，保持原驱动的返回格式。 */
    public function save($objectName, $filePath)
    {
        try {
            $result = $this->client->uploadFile($this->bucket, $objectName, $filePath);
        } catch (OssException $e) {
            return ['save' => false, 'msg' => $e->getMessage()];
        }
        return isset($result['info']['url'])
            ? ['save' => true, 'msg' => '上传成功', 'url' => $result['info']['url']]
            : ['save' => false, 'msg' => '保存失败'];
    }

    /** 按原驱动的批量删除接口删除对象。 */
    public function del($filePath)
    {
        try {
            $this->client->deleteObjects($this->bucket, (array)$filePath);
        } catch (OssException $e) {
            return ['save' => false, 'msg' => $e->getMessage()];
        }
        return ['save' => true, 'msg' => '删除成功'];
    }
}
