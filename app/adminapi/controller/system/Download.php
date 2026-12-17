<?php

namespace app\adminapi\controller\system;
use app\common\annotation\ControllerAnnotation;
use app\common\annotation\NodeAnotation;

use app\common\model\SystemDownload;
use app\common\controller\CommonController;
use app\common\support\ApiResponse;
use app\common\constants\AdminConstant;

/**
 * 下载中心（vben端）
 *
 * @ControllerAnnotation(title="下载中心")
 */
class Download extends CommonController
{
    public function __construct()
    {
        $this->model = new SystemDownload();
    }

    /**
     * 下载任务列表：非超管仅可见自己生成的下载任务（uid隔离）
     */
    /** @NodeAnotation(title="列表") */
    public function index()
    {
        $param = input('post.');
        $where = [];
        // 数据库返回值可能是字符串，转换后再判断超管角色，避免误过滤。
        if ((int)request()->userInfo['role'] !== AdminConstant::SUPER_ADMIN_ROLE) {
            $where[] = ['uid', '=', request()->userInfo['id']];
        }
        $data = $this->model->buildTableParames($param, $where);

        $this->ok(ApiResponse::page($data['data'], intval($data['count'])));
    }
}
