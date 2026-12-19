<?php

namespace app\adminapi\controller\system;
use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;

use app\common\model\SystemUpload;
use app\common\controller\CommonController;
use app\common\support\ApiResponse;
use app\common\constants\AdminConstant;
use app\common\service\UploadService;

/**
 * 上传管理（vben端）
 * 列表响应改用vben分页结构，上传/删除结果改用API成功/失败格式
 * （UploadService原生返回code 1成功/0失败，与vben"0为成功"的约定相反，必须转换后输出）
 *
 * @ControllerAnnotation(title="上传管理")
 */
class Upload extends CommonController
{
    /**
     * 存储位置文案（与旧后台列表展示一致）
     * @var array
     */
    public array $uploadTypeArr = [0 => '本地', 1 => '七牛云', 2 => '腾讯云', 3 => '阿里云'];

    /**
     * 使用状态文案（0未使用：上传后未在任何业务数据中投用，超期由定时任务清理）
     * @var array
     */
    public array $statusArr = [0 => '未使用', 1 => '已使用'];

    public function __construct()
    {
        $this->model = new SystemUpload();
    }

    /**
     * 上传记录列表（管理员全量可搜，其他角色仅自己的记录）
     */
    /** @NodeAnotation(title="列表") */
    public function index()
    {
        $param = input('post.');
        $where = [];

        if (!empty($param['search']['time'])) {
            $time = explode(' - ', $param['search']['time']);
            $where[] = ['create_time', '>=', strtotime($time[0])];
            $where[] = ['create_time', '<=', strtotime($time[1])];
        }

        if (!empty($param['search']['original_name'])) {
            $where[] = ['original_name', 'like', '%' . $param['search']['original_name'] . '%'];
        }

        if (!empty($param['search']['url'])) {
            $where[] = ['url', 'like', '%' . $param['search']['url'] . '%'];
        }

        if (!empty($param['search']['mime'])) {
            $where[] = ['mime', 'like', '%' . $param['search']['mime'] . '%'];
        }

        if (isset($param['search']['upload_type']) && $param['search']['upload_type'] !== '') {
            $where[] = ['upload_type', '=', $param['search']['upload_type']];
        }

        // isset判断支持搜索status=0（未使用），empty会把"未使用"误判为空
        if (isset($param['search']['status']) && $param['search']['status'] != '') {
            $where[] = ['status', '=', intval($param['search']['status'])];
        }

        // 管理员可按用户搜索，其他角色只能查看自己的上传记录
        if (request()->userInfo['role'] == AdminConstant::SUPER_ADMIN_ROLE) {
            if (isset($param['search']['uid']) && $param['search']['uid'] != '') {
                $where[] = ['uid', '=', $param['search']['uid']];
            }
        } else {
            $where[] = ['uid', '=', request()->userInfo['id']];
        }

        $data = $this->model->buildTableParames($param, $where);
        $username = [];
        foreach ($data['data'] as &$v) {
            // 完整访问地址按记录的存储方式拼接（数据存通用相对路径）
            $v['full_url'] = zz_file_url($v['url'], $v['upload_type']);
            $v['upload_type_text'] = $this->uploadTypeArr[$v['upload_type']] ?? '未知';
            $v['status_text'] = $this->statusArr[$v['status']] ?? '未知';
            if (empty($username[$v['uid']])) {
                $v['username'] = \app\common\model\SystemUser::where('id', $v['uid'])->value('username');
                $username[$v['uid']] = $v['username'];
            } else {
                $v['username'] = $username[$v['uid']];
            }
        }

        $this->ok(ApiResponse::page($data['data'], intval($data['count'])));
    }

    /**
     * 素材库（图片选择组件数据源，仅图片；非管理员仅自己的图片）
     */
    /** @NodeAnotation(title="素材库") */
    public function files()
    {
        $param = input('post.');
        $where = [['mime', 'like', 'image/%']];

        // 管理员获取所有图片，其他角色只获取自己的
        if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE) {
            $where[] = ['uid', '=', request()->userInfo['id']];
        }

        if (!empty($param['search']['original_name'])) {
            $where[] = ['original_name', 'like', '%' . $param['search']['original_name'] . '%'];
        }

        $param['limit'] = !empty($param['limit']) ? $param['limit'] : 18;
        $data = $this->model->buildTableParames($param, $where, '', [], [['field', 'id,url,upload_type,image_info,original_name,mime,create_time']], false, 60);

        // 完整访问地址按记录的存储方式拼接（数据存通用相对路径）
        foreach ($data['data'] as &$v) {
            $v['full_url'] = zz_file_url($v['url'], $v['upload_type']);
        }

        $this->ok(ApiResponse::page($data['data'], intval($data['count'])));
    }

    /**
     * 删除上传文件：同步删除物理/云文件与记录；非管理员只能删自己的
     */
    /** @NodeAnotation(title="删除") */
    public function del()
    {
        $param = input('post.');
        $rows = $this->model->field('id,uid,url,upload_type,original_name')->where('id', 'in', $param['id'])->select();

        // 非管理员只能删除自己的上传记录
        if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE) {
            foreach ($rows as $v) {
                if ($v['uid'] != request()->userInfo['id']) {
                    $this->fail('当前数据不属于当前用户');
                }
            }
        }

        $nameArr = [];
        foreach ($rows as $v) {
            $nameArr[] = $v['original_name'];
            // 同步删除物理文件与云文件（按记录的存储方式路由，内部同时删除上传记录）
            UploadService::del($v['url'], $v['upload_type']);
        }
        // 兜底删除记录（物理文件不存在时UploadService::del内部已删，此处幂等）
        $this->model->where('id', 'in', $param['id'])->delete();
        add_log('删除上传文件成功，共' . count($nameArr) . '个，文件名：' . implode(',', $nameArr));
        $this->ok('', '删除成功');
    }

    /**
     * 文件上传（登录即可用：头像/LOGO等表单通用，与旧后台index/upload白名单口径一致）。
     * 品牌图片使用常规随机路径，避免覆盖已使用文件及跨存储路径不一致。
     * 业务文件按 type 分目录存放：commodity商品封面 / pay支付图标 / avatar头像，其余走 common。
     */
    public function upload()
    {
        $type = input('type');
        // 覆盖站点 Logo 或图标会修改公共文件，必须拥有配置编辑权限。
        if (in_array($type, ['logo_image', 'favicon'], true)
            && (int)request()->userInfo['role'] !== AdminConstant::SUPER_ADMIN_ROLE
            && \app\common\service\RoleService::auth('system.config/edit') !== true) {
            $this->fail('没有权限修改站点配置文件');
        }
        $folder = in_array($type, ['commodity', 'pay', 'avatar'], true) ? $type : 'common';
        $result = UploadService::upload($folder);
        // UploadService成功code=1/失败code=0，与vben"0为成功"约定相反，转换后输出
        if (!empty($result['code']) && $result['code'] == 1) {
            $this->ok($result['data'] ?? [], $result['msg'] ?? '上传成功');
        }
        $this->fail($result['msg'] ?? '上传失败');
    }

    /**
     * 上传文件访问前缀（前端拼接云存储文件完整地址用：云端=访问域名+保存路径，本地为空走站点相对路径）
     */
    public function config()
    {
        $this->ok(['prefix' => rtrim(zz_file_url(), '/')]);
    }
}
