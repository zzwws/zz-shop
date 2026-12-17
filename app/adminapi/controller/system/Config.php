<?php

namespace app\adminapi\controller\system;
use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;

use app\common\model\SystemConfig;
use app\common\model\SystemRole;
use app\common\controller\CommonController;
use app\common\service\UploadService;
use think\facade\Cache;

/**
 * 配置管理（vben端）
 * GET返回可编辑配置键值对（编辑表单回显），POST按白名单写入
 *
 * @ControllerAnnotation(title="配置管理")
 */
class Config extends CommonController
{
    /**
     * 允许写入的键白名单（与旧后台一致，遍历POST按表里已存在的键写入时，
     * 不设白名单可越权改写任意配置键（如上传扩展白名单/IP归属API地址））
     */
    const EDITABLE_KEYS = [
        'url', 'title', 'keywords', 'description', 'footer', 'email', 'phone', 'qq', 'weixin',
        'renderer', 'viewport', 'logo_title', 'logo_image', 'favicon',
        'e_status', 'e_smtp_secure', 'e_host', 'e_port', 'e_username', 'e_password',
        'e_from_name', 'e_set_from', 'e_char_set',
        'upload_type', 'upload_allow_ext', 'upload_allow_size',
        'qnoss_bucket', 'qnoss_access_key', 'qnoss_secret_key', 'qnoss_domain', 'qnoss_save_path',
        'tecos_bucket', 'txcos_secret_id', 'txcos_secret_key', 'txcos_region', 'txcos_domain', 'txcos_save_path',
        'alioss_bucket', 'alioss_access_key_id', 'alioss_access_key_secret', 'alioss_endpoint', 'alioss_domain', 'alioss_save_path',
        'cdn_type', 'cdn_qnoss_access_key', 'cdn_qnoss_secret_key',
        'cdn_txcos_access_key', 'cdn_txcos_secret_key',
        'cdn_alioss_access_key', 'cdn_alioss_secret_key',
        'sms_status',
        'ali_sign', 'ali_AccessKeyId', 'ali_Secret',
        'ip_region_api', 'ip_region_field',
    ];

    /** 拒绝可执行扩展，防止配置页面放开可被服务器执行的上传类型。 */
    private function hasDangerExt(string $extensions): bool
    {
        $dangerous = ['php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'pht', 'phps', 'jsp', 'jspx', 'asp', 'aspx', 'ashx', 'asmx', 'exe', 'cgi', 'pl', 'sh', 'shtml', 'htaccess'];
        foreach (explode(',', strtolower($extensions)) as $extension) {
            if (in_array(ltrim(trim($extension), '.'), $dangerous, true)) {
                return true;
            }
        }
        return false;
    }

    public function __construct()
    {
        $this->model = new SystemConfig();
    }

    /**
     * 配置读取与保存（同一节点system.config/edit，按请求方法分支——节点串必须与旧后台一致，
     * 新造节点串不在zz_system_node中会被RBAC整体拦死）：
     * GET返回可编辑配置键值对供编辑表单回显（暴露面与旧后台配置编辑页一致），POST按白名单写入
     */
    /** @NodeAnotation(title="编辑") */
    public function edit()
    {
        if (request()->isGet()) {
            // 只回显可编辑配置，避免将其他模块的密钥泄露给配置页面。
            $visibleKeys = array_diff(self::EDITABLE_KEYS, ['ali_AccessKeyId', 'ali_Secret']);
            $config = $this->model->field('k,v')->whereIn('k', $visibleKeys)->select()->toArray();
            $data = [];
            foreach ($config as $v) {
                $data[$v['k']] = $v['v'];
            }
            $this->ok($data);
        }

        $param = input('post.');
        $settings = [];
        foreach ($param as $k => $v) {
            // 白名单外的键直接忽略：仅表单字段可写，防止附加键越权改写上传白名单等安全相关配置
            if (!in_array($k, self::EDITABLE_KEYS)) {
                continue;
            }
            // 短信凭据不回显，空值表示保留原值，避免普通保存意外清空。
            if (in_array($k, ['ali_AccessKeyId', 'ali_Secret'], true) && $v === '') {
                continue;
            }
            // 上传扩展白名单硬校验：拒绝可执行扩展入库（配置被改即等价RCE入口，见UploadService兜底）
            if ($k === 'upload_allow_ext' && $this->hasDangerExt((string)$v)) {
                $this->fail('上传格式中包含不允许的可执行类型（php/phtml/phar/jsp/asp/aspx/exe等）');
            }
            $settings[$k] = $v;
        }
        // 旧版本可能尚无部分可选配置键，沿用原有兼容行为；其余更新在事务中提交。
        \think\facade\Db::transaction(function () use ($settings) {
            foreach ($settings as $k => $v) {
                $this->model->where('k', $k)->update(['v' => $v]);
            }
        });
        // 保存成功后设置项里的文件地址（LOGO、favicon等）标记为已使用，避免被定时任务当未使用文件清理
        UploadService::markUsed(array_values($param));
        Cache::tag('zz_system_config')->clear();
        $rows = SystemRole::field('id')->select();
        foreach ($rows as $v) {
            cache('zz_systemInit_' . $v->id, null);
        }
        add_log('修改配置信息成功');
        $this->ok('', '修改成功');
    }
}
