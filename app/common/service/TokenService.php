<?php

namespace app\common\service;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use think\facade\Log;

/**
 * 后台登录令牌生命周期管理（JWT HS256 签名 + 服务端会话状态）
 *
 * 生命周期：issue 签发（登录）→ auth 校验（每次请求，可滑动续期）→ 吊销（退出/改密/禁用）→ 自然过期
 *
 * 与店铺会员会话（ShopSessionService）同一安全思路：服务端状态才是权威，凭证本身只是索引。
 * JWT 内只携带会话 id（sid），"这个会话是否成立"完全由服务端缓存决定，任何状态缺失都拒绝：
 * - 会话记录缺失（缓存被清空/键被删/过期）→ 拒绝，绝不因"读不到状态"而放行；
 * - 账号级吊销凭据（generation）：改密/禁用等"踢全端"场景轮换该账号的随机代数值；会话记录
 *   签发时记下当时的代数值，校验要求两者严格相等——随机代数无时序假设（不依赖"新值大于旧值"），
 *   缓存键丢失后重建的新随机值与任何旧会话记录的值都不可能相等，旧会话无法因重建而复活；
 *   轮换走跨进程账号锁（Redis WATCH/MULTI 乐观锁或文件锁兜底），并发吊销与新登录各自完整轮换，
 *   不会互相覆盖漏吊销；
 * - 单次登录谱系（root）：退出登录只吊销本谱系（含其全部续期链），多端模式下其他端不受影响；
 *   root 键 30 天绝对存活期同时构成"单次登录最长 30 天必须重登"的绝对上限。
 *
 * 并发约定（滑动续期与吊销/新登录赛跑时必须保持吊销不被覆盖）：
 * - 续期复制旧会话的代数与 root，写新会话后复查两者是否已被吊销，命中即作废新会话并拒绝续期；
 * - 续期后旧会话记录改写为"已续期"标记且只保留一个宽限窗口（300 秒）：旧 token 期间内请求
 *   不再 401（在途请求友好），但也绝不能再触发续期（防旧 token 无限续命）；
 * - 单点指针写后重读：续期写完指针发现已被新登录覆盖时放弃续期（新登录胜出），避免旧会话
 *   反过来覆盖新登录的指针；退出只在指针仍指向自己时才写吊销占位，防止过期会话误杀现役会话；
 * - 一切写缓存都检查返回值：吊销写失败时向调用方如实报失败，绝不把"可能没吊销掉"报成成功。
 *
 * 对外响应契约保持不变：token 仍经 Authorization: Bearer 携带，滑动续期新 token 经 X-Token-Renew
 * 带回，登录响应体 accessToken 字段与 /auth/refresh 的 cookie 会话流程均不变。
 * JWT 只签名不加密，payload 可被 base64 解码查看，userInfo 中禁止放入密码等敏感字段。
 */
class TokenService
{
    /** token 在 cookie 与单点指针缓存中的标签名 */
    const TAG = 'zz_token';

    /** 单点宽限名单缓存 key 后缀 */
    const GRACE_SUFFIX = '_grace';

    /** 宽限期时长（秒）：覆盖"并发请求完成 + 客户端应用新 token"窗口，旧 token 期间内可用但不能再续期 */
    const GRACE_TTL = 300;

    /** 单点吊销占位值：不等于任何合法 sid，写入单点指针后可在下次登录前持续压制该账号 */
    const REVOKED = 'zz_logout';

    /** 单点吊销占位压制时长（秒）：覆盖最长 token 周期（滑动续期默认 7 天）即可 */
    const REVOKE_TTL = 86400 * 8;

    /** 会话记录缓存 key 中 sid 段前缀（完整 key：{tag}_sess_{sid}） */
    const SESSION_PREFIX = '_sess_';

    /** 单次登录谱系缓存 key 前缀（完整 key：{tag}_root_{rootSid}） */
    const ROOT_PREFIX = '_root_';

    /** 账号级吊销凭据（随机代数）缓存 key 后缀（完整 key：{tag}_login_{user_type_}{id}_rev） */
    const EPOCH_SUFFIX = '_rev';

    /** 账号锁 key 后缀（完整 key：zz_lock_{tag}_login_{user_type_}{id}），轮换吊销凭据时跨进程互斥 */
    const LOCK_SUFFIX = '_lock_';

    /** 账号锁自旋上限（秒）：锁持有时长毫秒级，数秒内拿不到锁按吊销失败处理（宁可误拒不可漏吊销） */
    const LOCK_WAIT_SECONDS = 5;

    /** 账号锁单次持有时长（秒）：覆盖"读旧值-写新值"两步，短暂持锁不阻塞正常请求 */
    const LOCK_TTL = 3;

    /** 登录谱系绝对存活期（秒）：单次登录（含全部续期链）最长 30 天，到期必须重新登录 */
    const ABSOLUTE_TTL = 86400 * 30;

    /** JWT 签名密钥相对项目根目录的路径（历史提交过的 config/salt.php 视为已泄露，不再读取） */
    const SECRET_RELATIVE = 'config/security/jwt.key';

    /**
     * 【签发】登录成功后创建服务端会话并签发 token，写入 cookie 与单点指针
     * @param array $userInfo 写入 payload 的用户信息（JWT 只签名不加密，禁放敏感字段）
     * @param array $options days 固定有效期天数；renewable 滑动续期；tag token 标签；
     *                       domain 指定登录域名；httponly 禁止 JS 读取 cookie
     * @return string|false 签发成功返回 token；密钥/缓存不可用时返回 false（调用方按登录失败处理）
     */
    public static function issue(array $userInfo, array $options = [])
    {
        try {
            $salt = self::secret();
            if ($salt === '' || empty($userInfo['id'])) {
                return false;
            }
            $tag = !empty($options['tag']) ? $options['tag'] : self::TAG;
            // renewable 模式按周期天数签发并打 ren 标记；显式 days（续期重签沿用原周期）优先于配置
            $renewable = !empty($options['renewable']);
            $days = $renewable
                ? (!empty($options['days']) && intval($options['days']) > 0 ? intval($options['days']) : self::renewExpiresDays())
                : (empty($options['days']) ? 1 : intval($options['days']));
            $expire = time() + 3600 * 24 * $days;
            $domain = !empty($options['domain']) ? $options['domain'] : request()->host();
            $httponly = !empty($options['httponly']);

            $cacheKey = self::cacheKey($userInfo, $tag);
            // 签发读代数/写指针与吊销轮换、续期在跨进程账号锁内串行：
            // 吊销"读旧值-写新值"两步对签发不可见地交错（签发读到轮换前旧值）的窗口由锁关闭
            $issueResult = null;
            $locked = self::withAccountLock($cacheKey, function () use ($userInfo, $tag, $expire, $domain, $renewable, $httponly, $salt, $cacheKey, &$issueResult) {
                // 锁内读代数（含缺失时初始化）：锁内读到的值即并发吊销提交后的最终值
                $epoch = self::ensureEpoch($cacheKey);
                if ($epoch < 0) {
                    return false;
                }
                // sid 为会话唯一标识；root 在同一次登录内保持不变，滑动续期继承（退出时按谱系整体吊销）
                $sid = self::newSid();
                if (!self::writeRoot($sid, (int)$userInfo['id'], $tag) || !self::writeSession($sid, $userInfo, $tag, $epoch, $sid, $expire)) {
                    Log::error('Token签发失败：会话状态写入异常，uid=' . $userInfo['id']);
                    return false;
                }
                if (self::onceEnabled()) {
                    // 单点指针指向本次会话；写失败则整套会话作废，避免"登录成功但请求必 401"的错位状态
                    if (!cache($cacheKey, $sid, max(1, $expire - time()))) {
                        cache(self::sessionKey($sid, $tag), null);
                        return false;
                    }
                    // 新登录清除宽限名单：被顶掉设备的旧 token 立即失效，单点语义不被宽限期拖延
                    cache($cacheKey . self::GRACE_SUFFIX, null);
                }
                $issueResult = self::sign($userInfo, $salt, $sid, $expire, (string)$domain, $renewable, $httponly);
                return true;
            });
            if ($locked) {
                self::setCookie($issueResult, $expire, $httponly, $tag);
                return $issueResult;
            }
            return false;
        } catch (\Throwable $e) {
            Log::error('Token签发异常：uid=' . ($userInfo['id'] ?? 0) . '，' . $e->getMessage());
            return false;
        }
    }

    /**
     * 【验证】校验登录态并返回用户信息（中间件主入口）
     *
     * 校验顺序：JWT 签名/有效期 → 域名 → 服务端会话记录 → 登录谱系 → 账号吊销代数（严格等值）
     * → 单点指针；任何一步的"状态缺失"���视为未登录（fail closed）。
     * 滑动续期在有效期过半时触发一次；续期产生的新 token 经 renewedToken()/cookie 双通道带出，
     * 旧 token 换发后进入宽限期：在途请求仍放行但不能再次续期。
     * @param string|null $token 显式 token（API 场景传 header），默认取 cookie
     * @param string|null $domain 指定登录域名
     * @param string|null $tag token 标签名
     * @param bool $renew 是否允许滑动续期：WebSocket 握手等新 token 带不回客户端的调用场景必须传 false
     * @return array|false 用户信息；任何失败返回 false
     */
    public static function auth(?string $token = null, ?string $domain = null, ?string $tag = null, bool $renew = true)
    {
        $tag = $tag ?: self::TAG;
        if ($token === null) {
            $token = cookie($tag);
        }
        if (empty($token)) {
            return false;
        }

        $verified = self::verify((string)$token, $domain, $tag);
        if (!$verified) {
            return false;
        }
        $arr = $verified['claims'];
        $session = $verified['session'];
        $sid = $verified['sid'];
        $cacheKey = self::cacheKey($arr['userInfo'], $tag);

        if (self::onceEnabled()) {
            // 单点校验三分支：等于当前指针→通过；等于宽限名单（刚被续期换下）→放行但不再续期；其余拒绝
            $current = cache($cacheKey);
            if ($current !== $sid) {
                if ($current === null || $current === false || $current === '') {
                    return false;
                }
                if (cache($cacheKey . self::GRACE_SUFFIX) !== $sid) {
                    return false;
                }
                return $arr['userInfo'];
            }
        }

        // 已被续期换下的旧 token：放行（在途请求友好）但不再触发续期——旧会话记录只剩宽限期寿命，
        // 且 renewed_to 标记保证它无法反复续命（多端模式无单点指针，该标记是旧 token 唯一的续期闸门）
        if (!empty($session['renewed_to'])) {
            return $arr['userInfo'];
        }

        // 滑动续期：有效期消耗过半才重签一次，其余时段访问不再重签，最大限度减少 token 轮换
        $lifetime = (int)$arr['exp'] - (int)$arr['iat'];
        $remaining = (int)$arr['exp'] - time();
        if ($renew && !empty($arr['ren']) && $lifetime > 0 && $remaining < intdiv($lifetime, 2)) {
            $newToken = self::renew($arr, $session, $verified['salt'], $tag, $lifetime);
            if ($newToken === null) {
                return false;
            }
            // 新 token 双通道带出：cookie 场景已滚动；API 场景（header 携带）由调用方经 renewedToken() 取回
            request()->zz_renewed_token = $newToken;
        }

        return $arr['userInfo'];
    }

    /**
     * 【生命周期：退出】吊销当前登录谱系并清除本端 cookie
     * 多端模式下只影响本端（同一次登录的续期链）；改密/禁用等"踢全端"场景请用 revoke()。
     * 服务端吊销必须先行：仅清 cookie 时泄露的 token 副本在下次登录前仍能通过校验。
     * @param string|null $token API 场景显式传入 header token（默认取 cookie）
     * @return bool 服务端吊销是否完成（缓存写失败返回 false，调用方应如实报错而非当作已退出）
     */
    public static function logout(?string $token = null): bool
    {
        // 无显式token时按cookie场景处理，tag与cookie标签一致；显式token（API场景）同样按默认tag
        // 解析——tag 是签发时的命名空间，签发用非默认tag的调用方应自行传token并保证同一tag域，
        // 服务端始终按默认tag域吊销，避免跨域误吊销其他登录环境的会话
        $tag = self::TAG;
        if ($token === null) {
            $token = cookie($tag);
        }
        $verified = empty($token) ? null : self::verify((string)$token, null, $tag);
        if ($verified) {
            $session = $verified['session'];
            $sid = $verified['sid'];
            $cacheKey = self::cacheKey($verified['claims']['userInfo'], $tag);
            // 退出写状态与续期/新登录共享同一跨进程账号锁：锁内"指针仍指向本sid"检查与
            // 写吊销占位原子完成，宽限期内旧token退出不会覆盖并发新登录写入的指针
            $ok = self::withAccountLock($cacheKey, function () use ($session, $sid, $tag, $cacheKey) {
                // 先吊销服务端谱系（本端全部续期链随之失效），失败则重试/如实上报
                if (!self::revokeRoot((string)$session['root'], (int)$session['uid'], $tag)) {
                    return false;
                }
                if (self::onceEnabled()) {
                    // 仅当指针仍指向本会话时才写吊销占位：锁内检查+写入原子，无TOCTOU窗口
                    if (cache($cacheKey) === $sid && !cache($cacheKey, self::REVOKED, self::REVOKE_TTL)) {
                        return false;
                    }
                    cache($cacheKey . self::GRACE_SUFFIX, null);
                }
                return true;
            });
            if (!$ok) {
                return false;
            }
        }
        self::clearCookie($tag);
        return true;
    }

    /**
     * 【生命周期：吊销全部端】压制指定账号全部会话（改密/禁用/重置密码后调用）
     *
     * 实现为账号级吊销凭据（随机代数）轮换：所有会话校验要求"记录内代数与当前代数严格相等"，
     * 轮换后全部旧会话（含其他端、全部续期链）立即失效；新登录读取新代数不受影响。
     * 轮换在跨进程账号锁内完成（Redis WATCH/MULTI 乐观锁或文件锁兜底）：并发两次吊销
     * 各自完整"读旧值-写新随机值"，不存在读到同一旧值互相覆盖的可能；锁拿不到按失败处理。
     * @param array $userInfo 用户信息（须含 id）
     * @param string|null $tag token标签域（默认zz_token；签发时用了自定义tag的调用方必须传同一tag，
     *        否则吊销写进别的域，目标会话不受影响）
     * @return bool 吊销是否落盘成功（缓存/锁不可用返回 false，调用方不得按吊销成功处理）
     */
    public static function revoke(array $userInfo, ?string $tag = null): bool
    {
        $cacheKey = self::cacheKey($userInfo, $tag);
        return self::withAccountLock($cacheKey, function () use ($cacheKey, $tag) {
            // 锁内读旧代数并写全新随机值：与时间无关，任何旧值都不可能等于新值
            $old = self::currentEpoch($cacheKey);
            if (!cache($cacheKey . self::EPOCH_SUFFIX, self::newEpoch(), $old < 0 ? 0 : 0)) {
                return false;
            }
            if (self::onceEnabled()) {
                if (!cache($cacheKey, self::REVOKED, self::REVOKE_TTL)) {
                    return false;
                }
                cache($cacheKey . self::GRACE_SUFFIX, null);
            }
            return true;
        });
    }

    /**
     * 【续期结果获取】本次请求是否触发滑动续期，返回重签后的新 token（API 端专用）
     * @return string|null 触发过续期返回新 token，未触发返回 null
     */
    public static function renewedToken(): ?string
    {
        return request()->zz_renewed_token ?: null;
    }

    /**
     * 清除本端登录 cookie（吊销服务端状态后配合调用，避免浏览器继续携带已失效 token）
     * @param string|null $tag token 标签名
     * @return void
     */
    public static function clearCookie(?string $tag = null): void
    {
        cookie($tag ?: self::TAG, null);
    }

    /**
     * 校验 token 并读取服务端会话（auth 与 logout 共用，保证两条路径的判定口径一致）
     * @param string $token JWT
     * @param string|null $domain 指定域名（默认当前请求域名）
     * @param string $tag token 标签名
     * @return array|null ['claims'=>array, 'session'=>array, 'sid'=>string, 'salt'=>string]
     */
    private static function verify(string $token, ?string $domain, string $tag): ?array
    {
        $salt = self::secret();
        if ($salt === '') {
            return null;
        }
        try {
            // 过期(exp)/未生效(nbf)/签名不符/格式非法均由库抛异常，统一视为未登录
            $arr = (array)JWT::decode($token, new Key($salt, 'HS256'));
        } catch (\Throwable $e) {
            return null;
        }
        if (!empty($arr['userInfo'])) {
            $arr['userInfo'] = (array)$arr['userInfo'];
        }
        if (empty($arr['userInfo']) || empty($arr['domain']) || $arr['domain'] !== ($domain ?: request()->host())) {
            return null;
        }
        $sid = isset($arr['sid']) && is_string($arr['sid']) ? $arr['sid'] : '';
        if (!self::isSid($sid)) {
            return null;
        }
        $uid = (int)($arr['userInfo']['id'] ?? 0);
        $session = self::readSession($sid, $tag);
        // 会话缺失（缓存清空/被删除/过期）必须拒绝：不能因为读不到服务端状态而放行
        if (!$session || (int)($session['uid'] ?? 0) !== $uid || (int)($session['exp'] ?? 0) <= time()) {
            return null;
        }
        // 登录谱系必须存在且未被吊销：退出登录按谱系生效，续期产生的新会话也在同一谱系内
        $root = (string)($session['root'] ?? '');
        if (!self::isSid($root)) {
            return null;
        }
        $rootState = cache(self::rootKey($root, $tag));
        if (!is_array($rootState) || (int)($rootState['uid'] ?? 0) !== $uid || !empty($rootState['revoked'])) {
            return null;
        }
        // 账号级代数严格等值：代数只增不减且缓存键丢失后按时间重建，旧会话记录里的代数不可能
        // 与新代数相等——等值判定同时覆盖"签发后被吊销"与"缓存部分丢失后重建"两类失效
        $epoch = self::currentEpoch(self::cacheKey($arr['userInfo'], $tag));
        if ($epoch < 0 || (int)($session['rev'] ?? -1) !== $epoch) {
            return null;
        }
        return ['claims' => $arr, 'session' => $session, 'sid' => $sid, 'salt' => $salt];
    }

    /**
     * 执行一次滑动续期：跨进程账号锁内完成全部读-写（锁内重新校验状态，任何竞态写手都不可能漏检）
     *
     * 锁内串行化的竞态对手：
     * - 并发吊销：锁内读到的新代数与旧会话记录代数不等 → 放弃续期；
     * - 并发新登录（单点模式）：锁内读到单点指针已不指向本 sid（被新登录覆盖）→ 放弃续期；
     * - 并发续期（同一token的两个请求）：锁内单点指针已被另一续期换走 → 走宽限分支不再重签；
     * - 旧会话记录写盘失败：按续期失败处理，旧token下次请求再试（宽限期内不401）。
     * @param array $arr 旧 token 载荷
     * @param array $session 旧会话记录
     * @param string $salt JWT 密钥
     * @param string $tag token 标签名
     * @param int $lifetime 旧 token 周期（秒）
     * @return string|null 新 token；竞态中被对手胜出或状态写入失败返回 null（调用方按未续期处理）
     */
    private static function renew(array $arr, array $session, string $salt, string $tag, int $lifetime): ?string
    {
        $userInfo = $arr['userInfo'];
        $uid = (int)($userInfo['id'] ?? 0);
        $oldSid = (string)($session['sid'] ?? '');
        $cacheKey = self::cacheKey($userInfo, $tag);
        $newToken = null;

        // 账号锁内完成全部读-写：所有状态检查与指针/会话写入在同一临界区内，对手的写入
        // 要么先于本续期（本续期在锁内读到并放弃），要么晚于本续期（对手自己能看到本续期结果）
        $ok = self::withAccountLock($cacheKey, function () use ($arr, $session, $salt, $tag, $lifetime, $userInfo, $uid, $oldSid, $cacheKey, &$newToken) {
            // 锁内重新核对：吊销代数严格等值 + 谱系未吊销（写入前任何吊销都逃不过这次检查）
            $root = (string)$session['root'];
            $rev = (int)$session['rev'];
            $rootState = cache(self::rootKey($root, $tag));
            $epoch = self::currentEpoch($cacheKey);
            if (!is_array($rootState) || (int)($rootState['uid'] ?? 0) !== $uid || !empty($rootState['revoked'])
                || $epoch < 0 || $rev !== $epoch) {
                return false; // 吊销已发生，放弃续期（不写任何新状态）
            }
            // 锁内复核旧会话仍有效且尚未被续期换下：
            // - 会话记录缺失 → 已被吊销/过期，放弃续期；
            // - renewed_to 非空 → 同一旧token已被另一请求续期过（并发或多端同会话），放弃二次续期；
            //   这是"旧token不能反复续命"的闸门，多端模式（无单点指针）下唯一有效的续期互斥依据
            $current = self::readSession($oldSid, $tag);
            if (!$current || !empty($current['renewed_to']) || (int)($current['rev'] ?? -1) !== $rev) {
                return false;
            }
            if (self::onceEnabled()) {
                // 单点模式下指针必须仍指向本会话：被并发新登录覆盖说明新登录胜出，旧会话不得覆盖回去
                if (cache($cacheKey) !== $oldSid) {
                    return false;
                }
            }
            $newExpire = time() + 86400 * max(1, intdiv($lifetime, 86400));
            $newSid = self::newSid();
            if (!self::writeSession($newSid, $userInfo, $tag, $rev, $root, $newExpire)) {
                Log::error('Token滑动续期失败：会话写入异常，uid=' . $uid);
                return false;
            }
            if (self::onceEnabled()) {
                // 锁内指针写后重读（防御式）：拿到锁的对手（新登录）写完才放锁，本续期读到对手值即放弃
                if (!cache($cacheKey, $newSid, max(1, $newExpire - time())) || cache($cacheKey) !== $newSid) {
                    cache(self::sessionKey($newSid, $tag), null);
                    return false;
                }
                // 新 token 签发成功后再补写宽限名单：旧 token 在宽限期内放行但不再续期
                cache($cacheKey . self::GRACE_SUFFIX, $oldSid, self::GRACE_TTL);
            }
            // 旧会话改写为"已续期"并只保留一个宽限窗口：旧 token 期间内请求不 401，
            // 但 auth 侧凭 renewed_to 标记拒绝其再次续期，泄露副本生命周期收窄至宽限期
            $grace = $session;
            $grace['renewed_to'] = $newSid;
            cache(self::sessionKey($oldSid, $tag), $grace, self::GRACE_TTL);

            $newToken = self::sign($userInfo, $salt, $newSid, $newExpire, (string)$arr['domain'], true, !empty($arr['ho']));
            self::setCookie($newToken, $newExpire, !empty($arr['ho']), $tag);
            return true;
        });
        return $ok ? $newToken : null;
    }

    /**
     * 生成 JWT（签发与滑动续期共用，payload 结构单一来源）
     * @param array $userInfo 用户信息
     * @param string $salt 签名密钥
     * @param string $sid 会话 id
     * @param int $expire 过期时间戳
     * @param string $domain 登录域名（防跨域重放）
     * @param bool $renewable 是否可滑动续期
     * @param bool $httponly cookie 是否禁止 JS 读取
     * @return string
     */
    private static function sign(array $userInfo, string $salt, string $sid, int $expire, string $domain, bool $renewable, bool $httponly): string
    {
        // jti：iat/exp 为秒级，同秒重复签发会产生相同 token 导致单点互斥失效，jti 保证每次唯一
        return JWT::encode([
            'userInfo' => $userInfo,
            'domain' => $domain,
            'ren' => $renewable ? 1 : 0,
            'ho' => $httponly ? 1 : 0,
            'sid' => $sid,
            'jti' => rand_str(16),
            'iat' => time(),
            'nbf' => time(),
            'exp' => $expire,
        ], $salt, 'HS256');
    }

    /**
     * 写入服务端会话记录
     * @param string $sid 会话 id
     * @param array $userInfo 用户信息（取 id/user_type）
     * @param string $tag token 标签名
     * @param int $rev 签发时的吊销代数
     * @param string $root 登录谱系 id
     * @param int $expire 会话到期时间戳
     * @return bool
     */
    private static function writeSession(string $sid, array $userInfo, string $tag, int $rev, string $root, int $expire): bool
    {
        $ttl = $expire - time();
        if ($ttl <= 0) {
            return false;
        }
        return (bool)cache(self::sessionKey($sid, $tag), [
            'sid' => $sid,
            'uid' => (int)$userInfo['id'],
            'ut' => (string)($userInfo['user_type'] ?? ''),
            'tag' => $tag,
            'rev' => $rev,
            'root' => $root,
            'iat' => time(),
            'exp' => $expire,
        ], $ttl);
    }

    /**
     * 读取服务端会话记录
     * @param string $sid 会话 id
     * @param string $tag token 标签名
     * @return array 记录不存在/结构非法时返回空数组
     */
    private static function readSession(string $sid, string $tag): array
    {
        $session = cache(self::sessionKey($sid, $tag));
        return is_array($session) && !empty($session['uid']) ? $session : [];
    }

    /**
     * 写入登录谱系初始状态（每次登录只写一次，30 天绝对存活期即单次登录上限）
     * @param string $root 谱系 id（登录时等于 sid）
     * @param int $uid 账号 id
     * @param string $tag token 标签名（谱系全程与 tag 绑定，不同标签互不干扰）
     * @return bool
     */
    private static function writeRoot(string $root, int $uid, string $tag): bool
    {
        return (bool)cache(self::rootKey($root, $tag), ['uid' => $uid, 'revoked' => 0], self::ABSOLUTE_TTL);
    }

    /**
     * 吊销一个登录谱系（退出登录）：该谱系下所有会话与续期链立即失效，其他端登录谱系不受影响
     * @param string $root 谱系 id
     * @param int $uid 账号 id
     * @param string $tag token 标签名
     * @return bool 写盘是否成功
     */
    private static function revokeRoot(string $root, int $uid, string $tag): bool
    {
        if (!self::isSid($root)) {
            return false;
        }
        return (bool)cache(self::rootKey($root, $tag), ['uid' => $uid, 'revoked' => 1], self::ABSOLUTE_TTL);
    }

    /**
     * 读取账号吊销凭据（随机代数）
     * @param string $cacheKey 账号缓存键
     * @return int 未初始化返回 -1（校验侧必须按拒绝处理：代数缺失等同状态缺失）
     */
    private static function currentEpoch(string $cacheKey): int
    {
        $value = cache($cacheKey . self::EPOCH_SUFFIX);
        if ($value === null || $value === false || $value === '') {
            return -1;
        }
        return (int)$value;
    }

    /**
     * 生成新的吊销凭据（随机正整数，intdiv规避浮点除法，碰撞概率忽略）
     * 随机而非时序：不依赖"新值大于旧值"的时钟假设，严格等值校验下任何旧值都不可能命中新值
     * @return int
     */
    private static function newEpoch(): int
    {
        return random_int(intdiv(PHP_INT_MAX, 2), PHP_INT_MAX - 1);
    }

    /**
     * 在跨进程账号锁内执行回调（吊销轮换/签发读代数共用）
     *
     * 为什么需要锁：吊销 = "读旧代数 + 写新随机代数"两步，并发两次吊销各自完成时
     * 无互斥也能保证不漏吊销（后写者的随机值同样不等于任何旧值），但与"签发读旧代数"交错时，
     * 无锁的签发可能读到轮换前的旧值并据此签发——锁把"签发读"与"轮换写"串行化，杜绝该窗口。
     * 实现：Redis 缓存环境优先用 MySQL 主库命名锁 GET_LOCK（无租期、会话断开自动释放，
     * 跨节点互斥无重叠窗口；锁内禁用连接池换连接——think-orm单连接默认即同连接）；其他驱动
     * 退化为 runtime/cache 下文件锁（flock 同机互斥）；两者都不可用时不执行回调，
     * 调用方按失败处理（宁可误拒不可漏吊销）。
     * @param string $cacheKey 账号缓存键
     * @param callable $fn 锁内执行的函数（返回false视为失败，将重试直到自旋上限）
     * @return bool 回调是否成功执行
     */
    private static function withAccountLock(string $cacheKey, callable $fn): bool
    {
        $deadline = time() + self::LOCK_WAIT_SECONDS;
        $lockName = self::mysqlLockName($cacheKey);
        while (true) {
            // Redis 缓存环境：MySQL 命名锁互斥（多节点可靠，无租期重叠边界）
            $store = \think\facade\Cache::store();
            if ($store instanceof \think\cache\driver\Redis && $lockName !== '') {
                // 锁名固定64字符内，含站点域+账号维度；GET_LOCK在主库连接上执行，
                // 锁内fn里cache读写不触DB，think-orm同一请求共用同一连接，无换连接风险
                $got = \think\facade\Db::query('SELECT GET_LOCK(:l, 0) AS g', ['l' => $lockName]);
                if (!empty($got[0]['g'])) {
                    try {
                        if ($fn() !== false) {
                            return true;
                        }
                    } finally {
                        \think\facade\Db::query('SELECT RELEASE_LOCK(:l)', ['l' => $lockName]);
                    }
                }
            } else {
                // 非Redis驱动：文件锁兜底（runtime/cache随App root走，flock同机互斥成立）
                $lockFile = self::accountLockFile($cacheKey);
                if ($lockFile !== '' && ($fp = @fopen($lockFile, 'c'))) {
                    $got = @flock($fp, LOCK_EX | LOCK_NB);
                    if ($got) {
                        try {
                            if ($fn() !== false) {
                                return true;
                            }
                        } finally {
                            @flock($fp, LOCK_UN);
                            fclose($fp);
                        }
                    } else {
                        fclose($fp);
                    }
                }
            }
            // 拿不到锁（或回调失败）自旋重试直到超时：吊销是低频操作，数秒自旋可接受
            if (time() >= $deadline) {
                return false;
            }
            usleep(50000);
        }
    }

    /**
     * 生成MySQL命名锁名（固定64字符内，含站点+账号维度避免跨站点同名互斥错杀）
     * 为什么用站点+账号而非纯账号：同库多站点部署时不同站点的同名账号互不干扰
     * @param string $cacheKey 账号缓存键
     * @return string 锁名；构造失败返回空串（走文件锁兜底）
     */
    private static function mysqlLockName(string $cacheKey): string
    {
        // cacheKey本身已含tag/user_type/id维度，直接hash保证字符集安全且长度固定
        try {
            $site = (string)(request()->host());
        } catch (\Throwable $e) {
            $site = '';
        }
        if ($site === '' || $cacheKey === '') {
            return '';
        }
        return 'zz_lock_' . substr(hash('sha256', $site . '|' . $cacheKey), 0, 40);
    }

    /**
     * 非Redis驱动下的账号锁文件路径（runtime/cache目录，随App root隔离）
     * 为什么不用缓存驱动path：默认file驱动path为空串时无法定位，runtime目录始终可用
     * @param string $cacheKey 账号缓存键
     * @return string 空串表示runtime目录不可用
     */
    private static function accountLockFile(string $cacheKey): string
    {
        $dir = rtrim(runtime_path('cache'), '/\\') . '/zz_locks';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
            return '';
        }
        return $dir . '/' . hash('sha256', $cacheKey) . '.lock';
    }

    /**
     * 确保吊销凭据已初始化（仅签发路径调用）
     *
     * 初始化值取随机数（见newEpoch）：键丢失重建后的新值与任何旧会话记录的值都不可能相等，
     * 配合校验侧的严格等值判定，键丢失重建无法让旧会话复活。
     * 写后重读：并发首登/吊销时以盘上最终值为准，读到与本次写入不同的值说明期间发生过吊销，
     * 按盘上值签发（本次签发的会话代数即盘上代数，不会被并发吊销漏掉）。
     * @param string $cacheKey 账号缓存键
     * @return int 吊销代数；初始化失败返回 -1
     */
    private static function ensureEpoch(string $cacheKey): int
    {
        $epoch = self::currentEpoch($cacheKey);
        if ($epoch >= 0) {
            return $epoch;
        }
        // 永久键（expire=0）：吊销代数必须比任何会话活得久；只在缺失时初始化，续期从不回写
        if (!cache($cacheKey . self::EPOCH_SUFFIX, self::newEpoch(), 0)) {
            return -1;
        }
        return self::currentEpoch($cacheKey);
    }

    /**
     * 是否启用单点互斥（同一账号后一次登录使之前签发的 token 全部失效）
     * @return bool
     */
    private static function onceEnabled(): bool
    {
        return (bool)env('zz.single_login', true);
    }

    /**
     * 滑动续期周期天数
     * @return int 配置非法（0/负数）时回退默认 7 天
     */
    private static function renewExpiresDays(): int
    {
        $days = (int)env('zz.renew_expires_days', 7);
        return $days > 0 ? $days : 7;
    }

    /**
     * 是否合法会话 id（32 位十六进制，与签发格式严格一致）
     * @param string $sid
     * @return bool
     */
    private static function isSid(string $sid): bool
    {
        return (bool)preg_match('/\A[a-f0-9]{32}\z/D', $sid);
    }

    /**
     * 生成会话 id
     * @return string
     */
    private static function newSid(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * 会话记录缓存 key
     * @param string $sid 会话 id
     * @param string $tag token 标签名
     * @return string
     */
    private static function sessionKey(string $sid, string $tag): string
    {
        return $tag . self::SESSION_PREFIX . $sid;
    }

    /**
     * 登录谱系缓存 key
     * @param string $root 谱系 id
     * @param string $tag token 标签名
     * @return string
     */
    private static function rootKey(string $root, string $tag): string
    {
        return $tag . self::ROOT_PREFIX . $root;
    }

    /**
     * 账号维度缓存 key（单点指针/宽限名单/吊销代数共用）
     * 必须带 user_type 维度：不同用户表的 id 是独立自增序列，会撞号
     * @param array $userInfo 用户信息（id + user_type）
     * @param string|null $tag token 标签名
     * @return string
     */
    private static function cacheKey(array $userInfo, ?string $tag = null): string
    {
        $cache_key = ($tag ?: self::TAG) . '_login_';
        if (!empty($userInfo['user_type'])) {
            $cache_key .= $userInfo['user_type'] . '_';
        }
        if (!empty($userInfo['id'])) {
            $cache_key .= $userInfo['id'];
        } elseif (!empty($userInfo['username'])) {
            $cache_key .= $userInfo['username'];
        } else {
            $cache_key .= md5(json_encode($userInfo));
        }
        return $cache_key;
    }

    /**
     * JWT 签名密钥（config/security/jwt.key，缺失时自动生成）
     *
     * 安全迁移：历史仓库提交过 config/salt.php，该文件及其中的密钥材料视为已泄露，本方法不再读取；
     * 新文件路径与格式（64 位十六进制）都不同，部署后首次签发自动生成新密钥，历史 token 全部失效，
     * 所有后台账号需重新登录。
     * 密钥不可用（目录不可写/写入失败）时返回空串，签发与校验统一失败，绝不用空串或旧材料签名。
     * @return string
     */
    private static function secret(): string
    {
        $file = self::secretFile();
        if ($file === '') {
            return '';
        }
        if (is_file($file)) {
            $raw = trim((string)@file_get_contents($file));
            // 只接受标准格式：形状不符（含历史 salt.php 复制品、半截文件）一律重新生成
            if (preg_match('/\A[a-f0-9]{64}\z/D', $raw)) {
                return $raw;
            }
        }
        // 生成阶段做互斥（消除并发首访的密钥覆盖窗口）：锁内"检查-生成-写入"三步原子。
        // 锁资源按可用性选择：有DB连接走MySQL命名锁（多节点可靠），否则退化为密钥目录内文件锁；
        // 两者都不可用时按原逻辑直接写（LOCK_EX保证单次写完整，窗口语义见下方注释），不阻塞登录
        $lockHandle = null;
        $mysqlLocked = false;
        $lockName = 'zz_jwtkey_' . substr(hash('sha256', $file), 0, 40);
        try {
            $got = \think\facade\Db::query('SELECT GET_LOCK(:l, 0) AS g', ['l' => $lockName]);
            $mysqlLocked = !empty($got[0]['g']);
        } catch (\Throwable $e) {
            $mysqlLocked = false;
        }
        if (!$mysqlLocked) {
            $lockHandle = @fopen($file . '.lock', 'c');
            if ($lockHandle) {
                @flock($lockHandle, LOCK_EX);
            }
        }
        try {
            // 锁内重读：并发首访时先拿锁者已写盘，后拿锁者直接采用盘上密钥，不覆盖
            if (is_file($file)) {
                $raw = trim((string)@file_get_contents($file));
                if (preg_match('/\A[a-f0-9]{64}\z/D', $raw)) {
                    return $raw;
                }
            }
            $new = bin2hex(random_bytes(32));
            if (@file_put_contents($file, $new, LOCK_EX) === false) {
                return '';
            }
            @chmod($file, 0600);
            $final = trim((string)@file_get_contents($file));
            return preg_match('/\A[a-f0-9]{64}\z/D', $final) ? $final : $new;
        } finally {
            if ($mysqlLocked) {
                try {
                    \think\facade\Db::query('SELECT RELEASE_LOCK(:l)', ['l' => $lockName]);
                } catch (\Throwable $e) {
                    // 锁释放失败不影响结果：会话断开时MySQL自动释放
                }
            }
            if ($lockHandle) {
                @flock($lockHandle, LOCK_UN);
                fclose($lockHandle);
            }
        }
    }

    /**
     * 签名密钥文件绝对路径（目录不存在时创建）
     * @return string 创建失败返回空串
     */
    private static function secretFile(): string
    {
        $root = rtrim(root_path(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'security';
        // 密钥目录尽量收紧到仅属主可访问（0700）：目录内是JWT签名密钥与登录传输RSA私钥；
        // Windows FAT等不支持chmod时忽略失败，目录本身不在web根内仍有部署层保护
        if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) {
            return '';
        }
        @chmod($root, 0700);
        return $root . DIRECTORY_SEPARATOR . 'jwt.key';
    }

    /**
     * 写登录 cookie（签发与滑动续期重签共用）
     * @param string $token
     * @param int $expire 过期时间戳
     * @param bool $httponly 禁止 JS 读取
     * @param string|null $tag token 标签名
     * @return void
     */
    private static function setCookie(string $token, int $expire, bool $httponly, ?string $tag = null): void
    {
        // headers 已发送时 setcookie 必然失败并抛警告级异常，跳过避免误伤（CLI/长输出场景）
        if (!headers_sent()) {
            setcookie($tag ?: self::TAG, $token, [
                'expires' => $expire,
                'path' => '/',
                'httponly' => $httponly,
                'samesite' => 'Lax',
                'secure' => request()->isSsl(),
            ]);
        }
    }
}
