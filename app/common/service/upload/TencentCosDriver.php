<?php

namespace app\common\service\upload;

use Qcloud\Cos\Client;

class TencentCosDriver
{
    private $client;
    private $bucket;

    /** 使用当前配置创建客户端，避免静态单例跨请求保留旧凭据。 */
    public function __construct(array $config)
    {
        $this->bucket = $config['tecos_bucket'];
        $this->client = new Client([
            'region' => $config['txcos_region'],
            'schema' => 'https',
            'credentials' => [
                'secretId' => $config['txcos_secret_id'],
                'secretKey' => $config['txcos_secret_key'],
            ],
        ]);
    }

    /** 上传时关闭文件句柄，使用 SDK 公开的数组访问读取结果。 */
    public function save($objectName, $filePath)
    {
        $file = @fopen($filePath, 'rb');
        if (!$file) {
            return ['save' => false, 'msg' => '文件信息有误'];
        }
        try {
            $result = $this->client->putObject(['Bucket' => $this->bucket, 'Key' => $objectName, 'Body' => $file]);
        } catch (\Exception $e) {
            return ['save' => false, 'msg' => $e->getMessage()];
        } finally {
            fclose($file);
        }
        return isset($result['Location'])
            ? ['save' => true, 'msg' => '上传成功', 'url' => 'https://' . $result['Location']]
            : ['save' => false, 'msg' => '保存失败'];
    }

    /** COS 删除成功通常不返回 Location，以 SDK 是否抛异常判断结果。 */
    public function del($filePath)
    {
        try {
            $this->client->deleteObject(['Bucket' => $this->bucket, 'Key' => $filePath]);
        } catch (\Exception $e) {
            return ['save' => false, 'msg' => $e->getMessage()];
        }
        return ['save' => true, 'msg' => '删除成功'];
    }
}
