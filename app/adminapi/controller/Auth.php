<?php

namespace app\adminapi\controller;

use app\common\controller\CommonController;

use app\common\support\ApiResponse;
use app\common\constants\AdminConstant;
use app\common\service\LoginGuard;
use app\common\service\LoginGuardException;
use app\common\service\RsaService;
use app\common\service\RoleService;
use app\common\service\TokenService;
use think\captcha\facade\Captcha;
use app\common\model\SystemUser;
use DomainException;

/**
 * 登录认证与登录态接口（对接vben前端）：
 * 登录防护（IP限流/账号锁定/等时校验/RSA解密）统一走LoginGuard，与旧后台共用一份逻辑；
 * token经登录响应体下发（accessToken），后续请求以 Authorization: Bearer 携带；
 * 会话与旧后台同一套TokenService单点机制：同账号两端互为单点，退出/禁用/改密即时全局生效
 *
 * @ControllerAnnotation(title="后台认证")
 */
class Auth extends CommonController
{
    /**
     * 登录页配置（免登录）：验证码开关与RSA公钥，前端据此渲染表单与加密提交
     */
    public function config()
    {
        $logoImage = (string)get_setting('logo_image');
        $favicon = (string)get_setting('favicon');
        $this->ok([
            // 与旧后台登录页同一开关：zz.captcha=true时登录必须携带图像验证码
            'captcha_enabled' => (bool)env('zz.captcha', true),
            'rsa_public' => RsaService::publicKey(),
            // 公开接口只提供品牌展示字段，不返回编辑配置或服务端密钥。
            'site_title' => (string)get_setting('title'),
            'logo_title' => (string)get_setting('logo_title'),
            // 地址统一按当前存储配置解析，空值保留给前端使用默认图标。
            'logo_image' => $logoImage !== '' ? zz_file_url($logoImage) : '',
            'favicon' => $favicon !== '' ? zz_file_url($favicon) : '',
        ]);
    }

    /**
     * 图形验证码（免登录）：think-captcha标准实现，值存session经cookie关联
     * @return \think\Response 图片响应
     */
    public function captcha()
    {
        return Captcha::create();
    }

    /**
     * 登录：RSA密文凭据 + 可选验证码 + keep_login滑动续期
     * 成功返回 accessToken（前端存localStorage，后续Bearer携带）与用户信息
     */
    public function login()
    {
        $captchaEnabled = (bool)env('zz.captcha', true);
        $post = request()->post();
        // 无论参数或验证码是否有效都计入 IP 频率，避免绕过限流。
        $guardError = '';
        try {
            LoginGuard::checkIpLimit();
        } catch (LoginGuardException $e) {
            $guardError = $e->getMessage();
        }
        if ($guardError !== '') {
            $this->fail($guardError);
        }
        $rule = [
            'username|用户名' => 'require',
            'password|密码' => 'require',
        ];
        if ($captchaEnabled) {
            $rule['captcha|验证码'] = 'require|captcha';
        }
        $this->validate($post, $rule);

        $guardError = '';
        try {
            // 仅接受 RSA 密文；账号锁定与密码校验使用统一防护服务。
            [$username, $password] = LoginGuard::decryptCredentials($post['username'] ?? null, $post['password'] ?? null);
            LoginGuard::checkAccountLock($username);
            $admin = LoginGuard::attempt($username, $password);
        } catch (LoginGuardException $e) {
            $guardError = $e->getMessage();
        }
        if ($guardError !== '') {
            $this->fail($guardError);
        }
        $admin = SystemUser::field('id,username,nickname,phone,email,head_img,pid,role,dept,post,data_scope,remarks,login_time,password')->findOrFail($admin['id']);
        // 签发前在用户行锁事务内复核密码：attempt校验与issue签发之间的窗口内密码可能被并发修改
        // （旧凭据持有者与新凭据持有者各有有效会话），行锁把"复核密码"与"签发token"串行化在
        // 改密事务的提交序之后，锁内哈希即提交时哈希；复核不过直接拒绝，无需签发后吊销
        $options = ['renewable' => !empty($post['keep_login']), 'httponly' => true];
        $token = null;
        try {
            $token = \app\adminapi\service\RoleIntegrityService::issueTokenWithLock(
                (int)$admin['id'],
                (string)$admin['password'],
                $password,
                $options
            );
        } catch (DomainException $e) {
            add_log('adminapi登录失败，用户名：' . $username . '，原因：' . $e->getMessage(), $admin['id']);
            $this->fail($e->getMessage());
        }
        if (!$token) {
            add_log('adminapi登录签发token失败，用户名：' . $username, $admin['id']);
            $this->fail('登录失败，请稍后重试');
        }
        LoginGuard::markSuccess($admin, $username);

        $this->ok(array_merge($this->userPayload($admin->toArray()), [
            'accessToken' => $token,
        ]));
    }

    /**
     * 退出登录：服务端吊销当前登录谱系（被顶token与泄露副本随谱系失效）
     * 吊销结果如实上报：缓存写失败时旧会话仍可用，必须让前端知道退出未完成（可重试）
     */
    public function logout()
    {
        $authorization = trim((string)request()->header('authorization', ''));
        $token = stripos($authorization, 'bearer ') === 0 ? trim(substr($authorization, 7)) : null;
        if (!TokenService::logout($token)) {
            add_log('adminapi退出登录失败：服务端吊销未完成', (int)(request()->userInfo['id'] ?? 0));
            $this->fail('退出失败，请重试');
        }
        $this->ok('');
    }

    /**
     * 刷新accessToken（免登录）：读取登录时下发的cookie会话重签access token。
     * 前端约定（vben refreshTokenApi）：本接口直接返回token字符串本体，HTTP 401表示刷新失败
     * （cookie会话同样过期/被吊销，前端走重新登录）。滑动续期已过半时本接口顺带续满周期。
     * @return \think\Response
     */
    public function refresh()
    {
        // 校验cookie中的会话（renew=true：到期过半自动重签续满周期，cookie同步滚动）
        $userInfo = TokenService::auth(null, null, null, true);
        if (!$userInfo) {
            ApiResponse::unauthorized();
        }
        // 续期触发时返回重签的新token；未触发返回当前仍有效的cookie token
        $token = TokenService::renewedToken() ?: cookie('zz_token');
        if (empty($token)) {
            ApiResponse::unauthorized();
        }
        // 直接返回token字符串本体（前端doRefreshToken取resp.data作为新token）
        return json($token);
    }

    /**
     * 当前登录用户信息：vben基础信息字段 + 个人资料/权限上下文原始字段
     */
    public function me()
    {
        $this->ok($this->userPayload(request()->userInfo));
    }

    /** 菜单与按钮使用同一套实际授权节点，避免界面展示后端仍会拒绝的操作。 */
    public function codes()
    {
        $codes = RoleService::auth();
        // resolveAuthIds失败（角色禁用等）时auth()返回错误字符串，按业务失败透出
        if (!is_array($codes)) {
            ApiResponse::fail((string)$codes);
        }
        $this->ok(array_values($codes));
    }

    /** 仅返回当前用户已授权节点的启用菜单图标，静态路由仍由前端权限码筛选。 */
    public function navigation()
    {
        $codes = RoleService::auth();
        if (!is_array($codes)) {
            $this->fail((string)$codes);
        }
        $rows = \app\common\model\SystemMenu::field('id,pid,href,icon')
            ->where('status', 1)->order('sort', 'asc')->select()->toArray();
        $allowed = array_fill_keys($codes, true);
        $icons = [];
        $parentIds = [];
        foreach ($rows as $row) {
            $href = str_replace('_', '', strtolower(trim((string)$row['href'])));
            if (str_starts_with($href, 'system.') && isset($allowed[$href])) {
                $icons[$href] = $row['icon'];
                $parentIds[(int)$row['pid']] = true;
            }
        }
        // 父级仅在存在已授权子菜单时返回，且只暴露图标，不泄露其他菜单数据。
        foreach ($rows as $row) {
            if ((int)$row['pid'] === 0 && isset($parentIds[(int)$row['id']])) {
                $icons['_parent'] = $row['icon'];
                break;
            }
        }
        $this->ok($icons);
    }

    /** 返回启用且有实际节点权限的内部入口，以及合法的 HTTP(S) 外链。 */
    public function quicklinks()
    {
        $codes = RoleService::auth();
        if (!is_array($codes)) {
            $this->fail((string)$codes);
        }
        $allowed = array_fill_keys($codes, true);
        $rows = \app\common\model\SystemQuick::field('id,title,icon,href')
            ->where('status', 1)->order('sort', 'asc')->order('id', 'asc')->select()->toArray();
        $links = [];
        foreach ($rows as $row) {
            $href = trim((string)$row['href']);
            // 内部链接只接受旧节点格式；配置页实际入口是 edit 而非历史 index。
            if (preg_match('#^system\.[a-z]+/(?:index|edit)$#D', $href)) {
                $node = $href === 'system.config/index' ? 'system.config/edit' : $href;
                if (($node !== 'system.config/edit' && !str_ends_with($node, '/index')) || !isset($allowed[$node])) {
                    continue;
                }
                $row['href'] = $node;
            } else {
                // 拒绝控制字符、反斜杠和用户信息，避免浏览器对地址产生歧义。
                if (preg_match('/[\x00-\x20\x7f]/', $href) || str_contains($href, '\\') || !filter_var($href, FILTER_VALIDATE_URL)) {
                    continue;
                }
                $url = parse_url($href);
                if (!$url || !in_array(strtolower($url['scheme'] ?? ''), ['http', 'https'], true)
                    || empty($url['host']) || isset($url['user']) || isset($url['pass'])) {
                    continue;
                }
                $row['href'] = $href;
            }
            $links[] = $row;
        }
        $this->ok($links);
    }

    /**
     * 系统公告（顶栏通知铃铛数据源）：取启用的公告按置顶排序取前10条，
     * 内容转纯文本供所有登录用户阅读；公告独立于个人收件箱，不记录个人已读状态。
     */
    public function notices()
    {
        $rows = \app\common\model\SystemNotice::field('id,title,content,create_time')
            ->where('status', 1)
            ->order('sort', 'desc')
            ->order('id', 'desc')
            ->limit(10)
            ->select()
            ->toArray();
        foreach ($rows as &$v) {
            $v['content'] = strip_tags((string)$v['content']);
            // 模型已将自动时间戳转换为日期字符串。
            $v['date'] = $v['create_time'] ?? '';
            $v['isRead'] = false;
        }
        $this->ok(array_values($rows));
    }

    /** 获取当前用户的收件箱和未读总数，分页避免通知增长后一次加载全部数据。 */
    public function notifications()
    {
        $userId = (int)request()->userInfo['id'];
        $page = max(1, (int)request()->get('page', 1));
        $query = \think\facade\Db::name('system_notification')->where('user_id', $userId);
        $unread = (clone $query)->where('is_read', 0)->count();
        $total = (clone $query)->count();
        $rows = $query->field('id,type,title,content,url,is_read,create_time')
            ->order('id', 'desc')->page($page, 50)->select()->toArray();
        foreach ($rows as &$row) {
            $row['url'] = \app\common\service\NotificationService::isSafeUrl((string)$row['url']) ? $row['url'] : '';
        }
        unset($row);
        $this->ok(['items' => $rows, 'unread' => $unread, 'total' => $total]);
    }

    /** 已读与删除只影响当前收件人的记录，批量操作作用于整个收件箱。 */
    public function notificationaction()
    {
        $action = (string)request()->post('action', '');
        $id = (int)request()->post('id', 0);
        if (!in_array($action, ['read', 'delete', 'read_all', 'clear'], true) || (in_array($action, ['read', 'delete'], true) && $id <= 0)) {
            $this->fail('通知操作参数不合法');
        }
        $query = \think\facade\Db::name('system_notification')->where('user_id', (int)request()->userInfo['id']);
        if ($id > 0 && in_array($action, ['read', 'delete'], true)) {
            $query->where('id', $id);
        }
        if (in_array($action, ['read', 'read_all'], true)) {
            $query->where('is_read', 0)->update(['is_read' => 1]);
        } else {
            $query->delete();
        }
        $this->ok();
    }

    /**
     * 组装vben用户信息负载（登录响应/auth/me共用）
     * JWT只签名不加密，此处仅含展示与权限上下文字段，无敏感凭据
     * @param array $admin 管理员行
     * @return array
     */
    protected function userPayload(array $admin): array
    {
        $isSuper = $admin['role'] == AdminConstant::SUPER_ADMIN_ROLE;
        return [
            // vben基础字段
            'userId' => (string)$admin['id'],
            'username' => $admin['username'],
            'realName' => $admin['nickname'] ?: $admin['username'],
            // 头像走统一文件地址拼接（本地/云存储同构）
            'avatar' => zz_file_url($admin['head_img']),
            'roles' => $isSuper ? ['super'] : ['admin'],
            // 个人资料与权限上下文：head_img保留通用相对路径供表单回显（提交时原样回传）
            'nickname' => $admin['nickname'],
            'phone' => $admin['phone'],
            'email' => $admin['email'],
            'head_img' => $admin['head_img'],
            'pid' => intval($admin['pid']),
            'role' => intval($admin['role']),
            'dept' => intval($admin['dept']),
            'post' => intval($admin['post']),
            'data_scope' => intval($admin['data_scope']),
            'remarks' => $admin['remarks'],
            'login_time' => !empty($admin['login_time']) ? date('Y-m-d H:i:s', $admin['login_time']) : '',
            'is_super' => $isSuper,
        ];
    }
}
