<?php

namespace app\common\controller;

use app\BaseController;
use app\common\support\ApiResponse;

/**
 * 后台 API 公共控制器，统一响应契约和参数校验失败格式。
 */
class CommonController extends BaseController
{
    /** 当前业务模型，供列表及数据权限逻辑复用。 */
    protected $model;

    /** 输出成功响应并结束当前请求。 */
    protected function ok($data = null, string $message = 'ok', array $headers = []): void
    {
        ApiResponse::ok($data, $message, $headers);
    }

    /** 输出业务失败响应并结束当前请求。 */
    protected function fail(string $message, $data = null, int $code = -1, int $status = 200): void
    {
        ApiResponse::fail($message, $data, $code, $status);
    }

    /** 保存已有记录：零行也可能只是值未变化，需确认记录仍存在。 */
    protected function saveExisting($key, $value, array $data, bool $clearQueryCache = false): bool
    {
        $query = $this->model->where($key, $value);
        if ($clearQueryCache) {
            $query->cache(true);
        }
        $result = $query->save($data);
        return $result !== false && ($result > 0 || $this->model->field($key)->where($key, $value)->find() !== null);
    }

    /** 参数校验失败时使用 API 格式，避免前端误判旧版响应。 */
    public function validate(array $data, $validate, array $message = [], bool $batch = false)
    {
        try {
            parent::validate($data, $validate, $message, $batch);
        } catch (\think\exception\ValidateException $e) {
            $this->fail($e->getMessage());
        }
        return true;
    }
}
