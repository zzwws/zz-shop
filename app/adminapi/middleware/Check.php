<?php
declare (strict_types = 1);

namespace app\adminapi\middleware;

use app\common\model\SystemUser;
use app\common\support\ApiResponse;
use app\common\service\IpService;
use app\common\service\RoleService;
use app\common\service\TokenService;
use think\Request;
use think\Response;

/**
 * adminapi登录态与权限校验（与admin应用Check同构，差异仅三点）：
 * 1、token经 Authorization: Bearer 头携带（SPA前端存储，不走cookie），显式传入TokenService::auth校验；
 * 2、失败响应用vben前端契约格式（401触发refresh-token流程），而非admin应用的跳转登录页；
 * 3、滑动续期重签产生的新token经 X-Token-Renew 响应头带回，前端拦截器替换本地token，
 *    避免依赖"宽限期(300秒)耗尽后401→refresh"的被动链路
 *
 * 权限模型fail-closed：节点串与旧后台完全同构（system.user/index等），凡未在zz_system_node
 * 登记的节点（含新控制器方法）一律拒绝，不存在"新增公开方法默认放行"的暴露面；
 * 免登录/免权限入口显式列在config('adminapi')白名单，与admin应用同一套写法
 */
class Check
{
    /**
     * 校验IP白名单、登录态、RBAC权限，并在响应头带回续期token
     * @param \think\Request $request
     * @param \Closure       $next
     * @return Response
     */
    public function handle(Request $request, \Closure $next)
    {
        // IP白名单校验（最前置，与admin应用共用同一份白名单，后台访问面口径一致）
        $ip = get_real_ip(true);
        if (!IpService::whiteCheck($ip)) {
            ApiResponse::forbidden('当前IP（' . $ip . '）不在后台访问白名单内，禁止访问');
        }

        $admin_config = config('adminapi');
        $current_pathinfo = explode('/', strtolower($request->pathinfo()));
        $current_controller = !empty($current_pathinfo[0]) ? $current_pathinfo[0] : 'index';
        $current_action = !empty($current_pathinfo[1]) ? $current_pathinfo[1] : 'index';
        $node = $current_controller . '/' . $current_action;
        // HTTP动词纪律（fail-closed）：读端点只收GET，写端点只收POST（能回显表单的*/edit保留GET），
        // 防GET可达写操作（诱导链接即可触发状态变更）与任意多段路径探测。新增读端点必须登记进readOnly，
        // 未登记的读端点会被当成写端点要求POST——宁可误拒不可误放
        $readOnly = [
            'auth/config', 'auth/captcha', 'auth/me', 'auth/codes', 'auth/navigation', 'auth/quicklinks', 'auth/notices', 'auth/notifications', 'index/pendingtasks',
            'system.option/index', 'system.upload/config', 'system.menu/addsub', 'update/info', 'menu/all', 'index/data', 'index/officialnotices', 'shop.catalog/options',
        ];
        if (count($current_pathinfo) !== 2 || !preg_match('#^[a-z]+(?:\.[a-z]+)?/[a-z]+$#D', $node)) {
            return json(['code' => -1, 'data' => null, 'error' => '接口不存在', 'message' => '接口不存在'], 404);
        }
        $methodOk = in_array($node, $readOnly, true)
            ? $request->isGet()
            : ($request->isPost() || (str_ends_with($node, '/edit') && $request->isGet()));
        if (!$methodOk) {
            return json(['code' => -1, 'data' => null, 'error' => '请求方法不受支持', 'message' => '请求方法不受支持'], 405);
        }

        // 验证登录（免登录规则写法同免权限：整控制器或精确节点，见matchRule）
        if (!$this->matchRule($admin_config['no_login_controller'], $current_controller, $current_action)) {
            // API场景token经header携带，显式传入校验；滑动续期重签发生在校验内（新token经响应头带回）
            $arr = TokenService::auth($this->bearerToken($request));
            if (!$arr) {
                ApiResponse::unauthorized();
            }

            $admin = SystemUser::cache(true)->findOrEmpty($arr['id'])->toArray();
            if (!$admin) {
                ApiResponse::unauthorized();
            } else if ($admin['status'] == 0) {
                // 禁用即服务端吊销会话：与admin应用一致，仅前端丢token时泄露的副本在下次登录前仍能通过单点校验
                TokenService::revoke(['id' => $arr['id']]);
                ApiResponse::unauthorized('账号已禁用');
            } else {
                // request->userInfo承载当前管理员：RoleService权限校验与CommonModel数据权限全部依赖此值，
                // 与admin应用同构赋值（不用常量，避免Swoole常驻内存跨请求泄漏）
                $request->userInfo = $admin;
            }
        }

        // 验证权限（节点串与admin应用完全同构：system.user/index等，角色授权数据两端共用一套）
        if (!$this->matchRule($admin_config['no_auth_controller'], $current_controller, $current_action)) {
            if (RoleService::auth($current_controller . '/' . $current_action) !== true) {
                ApiResponse::forbidden();
            }
        }

        $response = $next($request);

        // 本次请求触发过滑动续期重签：新token经响应头带回，前端拦截器替换本地token
        // （cookie场景由issue自动滚动，API场景Set-Cookie不被前端消费，必须显式带出）
        if ($token = TokenService::renewedToken()) {
            $response->header(['X-Token-Renew' => $token]);
        }
        return $response;
    }

    /**
     * 从Authorization头提取Bearer token
     * @param Request $request
     * @return string|null 无头或格式不符返回null（按未登录处理）
     */
    protected function bearerToken(Request $request)
    {
        $authorization = trim((string)$request->header('authorization', ''));
        if (stripos($authorization, 'bearer ') === 0) {
            return trim(substr($authorization, 7));
        }
        return '';
    }

    /**
     * 免校验规则匹配（no_login_controller与no_auth_controller共用，与admin应用Check同构）
     * 支持两种写法：整控制器（'auth'）与精确节点（'system.user/index'），
     * 精确写法用于只放行控制器内少数无敏感操作的方法，其余方法回归登录/权限校验
     * @param array $rules 免校验规则列表
     * @param string $controller 当前控制器（pathinfo首段，已小写，多级为点号形式）
     * @param string $action 当前方法（pathinfo次段，已小写）
     * @return bool 命中任一规则返回true
     */
    protected function matchRule(array $rules, $controller, $action)
    {
        foreach ($rules as $rule) {
            if (strpos($rule, '/') !== false) {
                // 精确节点：与"控制器/方法"全等比较（规则侧统一小写，pathinfo本身已小写）
                if (strtolower($rule) === $controller . '/' . $action) {
                    return true;
                }
            } else if ($rule === $controller) {
                // 整控制器
                return true;
            }
        }
        return false;
    }
}
