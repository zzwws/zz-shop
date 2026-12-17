<?php

namespace app\common\service;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use think\facade\Log;

/**
 * 登录令牌生命周期管理（JWT HS256签名，token经cookie携带）
 * 生命周期：issue签发（登录/注册）→ auth验证（每次请求，含滑动续期自动重签）→ revoke吊销（退出/禁用/改密）→ 自然过期
 * 注意：JWT只签名不加密，payload可被base64解码查看，userInfo中禁止放入密码等敏感字段
 * 单点机制：服务端缓存每账号当前唯一有效token，校验不一致即拒绝；仅"刚被重签换下"的旧token在宽限期内
 *      放行（并发请求不401、也不重签，防重签风暴），新登录会清除宽限名单使被顶token立即失效
 */
class TokenService
{
    /** token在cookie与单点缓存中的标签名 */
    const TAG = 'zz_token';

    /** 宽限名单缓存key后缀 */
    const GRACE_SUFFIX = '_grace';

    /** 宽限名单有效期（秒）：覆盖"并发请求完成+浏览器应用新cookie"窗口，期间并发请求放行且不再重签，到期旧token彻底失效，泄露副本生命周期从整周期收窄至此 */
    const GRACE_TTL = 300;

    /** 吊销占位值：不等于任何合法JWT，写入单点缓存后可在下次登录前持续压制该账号所有token */
    const REVOKED = 'zz_logout';

    /** 吊销压制时长（秒）：覆盖最长token周期（滑动续期默认7天）即可，下次登录签发时自动覆盖 */
    const REVOKE_TTL = 86400 * 8;

    /**
     * 【生命周期：签发】登录/注册成功后创建token，写入cookie与单点缓存
     * @param array $userInfo 写入payload的用户信息（JWT只签名不加密，可被解码查看，禁放敏感字段）
     * @param array $options 签发选项：days固定有效期天数（默认1天，到期必须重登）；
     *                       tag=zz_token为token标签名（默认zz_token，可以区分不同登录环境），
     *                       renewable=true为滑动续期模式（按renew_expires_days签发并打ren标记，
     *                       domain指定登录域名（默认当前域名，可指定域名通用token），
     *                       httponly=true为禁止JS读取cookie（默认禁止，需要js读取cookie改成false），
     *                       auth侧有效访问进入有效期过半时自动重签续满周期，周期内有访问即可长期有效；
     *                       重签时domain/httponly/tag均沿用原token记录值，保证新token与原签发选项完全一致）
     * @return string|false 签发成功返回token，失败返回false
     */
    public static function issue(array $userInfo, array $options = [])
    {
        $salt = self::secret();
        if (!$salt) {
            return false;
        }
        try {
            $tag = !empty($options['tag']) ? $options['tag'] : self::TAG;
            // renewable模式按周期天数签发并打ren标记，供auth侧识别可续期token；显式days（滑动续期重签时
            // 沿用原token实际周期）优先于config——config按应用/环境加载可能各不相同，沿用原周期避免续期周期漂移
            $renewable = !empty($options['renewable']);
            $days = $renewable
                ? (!empty($options['days']) && intval($options['days']) > 0 ? intval($options['days']) : self::renewExpiresDays())
                : (empty($options['days']) ? 1 : intval($options['days']));
            $expire = time() + 3600 * 24 * $days;
            $domain = !empty($options['domain']) ? $options['domain'] : request()->host();
            $httponly = !empty($options['httponly']);
            // domain绑Host：防止同账号token被拿到其他域名下重放（防跨域重放语义）；
            // jti唯一声明：iat/exp均为秒级，同秒内重复登录会生成完全相同的token导致单点互斥失效，jti保证每次签发唯一
            $token = JWT::encode([
                'userInfo' => $userInfo,
                'domain' => $domain,
                'ren' => $renewable ? 1 : 0,
                // httponly声明：滑动续期重签时沿用原cookie属性，避免重签后cookie丢失JS禁读保护
                'ho' => $httponly ? 1 : 0,
                'jti' => rand_str(16),
                'iat' => time(),
                'nbf' => time(),
                'exp' => $expire,
            ], $salt, 'HS256');
            // Log::info(sprintf('Token签发：uid=%d，tag=%s，domain=%s，renewable=%d，days=%d，ip=%s，到期=%s', $userInfo['id'] ?? 0, $tag, $domain, $renewable ? 1 : 0, $days, request()->ip(), date('Y-m-d H:i:s', $expire)));
            self::setCookie($token, $expire, $httponly, $tag);
            if (self::onceEnabled()) {
                $cache_key = self::cacheKey($userInfo, $tag);
                cache($cache_key, $token, $expire - time());
                // 新登录清除宽限名单：被顶掉设备的旧token立即失效，单点语义不被宽限期拖延
                cache($cache_key . self::GRACE_SUFFIX, null);
            }
            return $token;
        } catch (\Throwable $e) {
            // 签发异常原先被静默吞掉，线上掉线排查无从下手，至少留下异常入口
            Log::error('Token签发异常：uid=' . ($userInfo['id'] ?? 0) . '，' . $e->getMessage());
            return false;
        }
    }

    /**
     * 【生命周期：验证】校验当前请求登录态并返回用户信息（中间件主入口）
     * token来源：显式传入优先（API场景传header携带的token），否则取cookie；滑动续期模式下有效期消耗
     * 过半时自动重签一次续满整周期，其余时段访问不再重签，最大限度减少token轮换
     * token来源：显式传入优先（API场景传header携带的token），否则取cookie；滑动续期模式下进入有效期
     * 过半（剩余不足1天）时自动重签一次续满整周期，其余时段访问不再重签，最大限度减少token轮换
     * @param string|null $token 显式指定的token，默认取当前请求cookie
     * @param string|null $domain 指定登录域名
     * @param string|null $tag token标签名
     * @param bool $renew 是否允许滑动续期重签：HTTP请求路径保持默认true；WebSocket握手等新token带不回
     *        客户端的调用场景必须传false——该路径重签会换掉单点缓存却无人领取新token，宽限期(300秒)后
     *        客户端旧token全部401掉线
     * @return array|false 用户信息数组；任何失败（无token/过期/签名不符/跨域/单点不匹配/已吊销）返回false
     */
    public static function auth(?string $token = null, ?string $domain = null, ?string $tag = null, bool $renew = true)
    {
        // 标签名在此处统一落定（空值回退默认），后续cookie读取、单点缓存key、重签选项共用同一值
        $tag = $tag ?: self::TAG;
        if ($token === null) {
            $token = cookie($tag);
        }
        if (empty($token)) {
            return false;
        }
        $salt = self::secret();
        if (!$salt) {
            return false;
        }

        try {
            // 过期(exp)/未生效(nbf)/签名不符/格式非法均由库抛异常，统一视为未登录
            $arr = (array)JWT::decode($token, new Key($salt, 'HS256'));
        } catch (\Throwable $e) {
            return false;
        }

        // decode返回stdClass，嵌套的userInfo需手动转回数组，保持与调用方（$arr['id']）的用法兼容
        if (!empty($arr['userInfo'])) {
            $arr['userInfo'] = (array)$arr['userInfo'];
        }

        if (empty($arr['userInfo']) || empty($arr['domain']) || $arr['domain'] !== ($domain ?: request()->host())) {
            return false;
        }
        // Log::info('用户信息：'.json_encode($arr));
        if (self::onceEnabled()) {
            $cache_key = self::cacheKey($arr['userInfo'], $tag);
            // 单点校验三分支：等于缓存token→通过；等于宽限名单token（刚被重签换下）→放行但不再重签；
            // 其余（被新登录顶掉/退出或改密占位吊销）一律拒绝——
            // Log::info('单点登录：token->'.$token.'，cache_key->'.$cache_key);
            $cache_token = cache($cache_key);
            if ($cache_token && $token !== $cache_token) {
                if (cache($cache_key . self::GRACE_SUFFIX) !== md5($token)) {
                    // 拒绝明细日志：掉线排查入口——缓存空(被吊销/丢失)、值不同(被顶号/重签后超宽限)可从此区分
                    $cache_desc = ($cache_token === null || $cache_token === false || $cache_token === '')
                        ? '空' : ($cache_token === self::REVOKED ? '已吊销占位' : substr(md5((string)$cache_token), 0, 8));
                    // Log::info(sprintf('Token单点校验拒绝：uid=%d，tag=%s，缓存token=%s，请求token_md5=%s，ip=%s', $arr['userInfo']['id'] ?? 0, $tag, $cache_desc, substr(md5($token), 0, 8), request()->ip()));
                    return false;
                }
                return $arr['userInfo'];
            }
        }

        // 滑动续期（签发时renewable=true）：有效期消耗过半才重签一次续满整周期，并发请求同持旧token时
        // 仅首个触发重签，其余走宽限名单放行，不会连锁重签；$renew=false的调用方（WebSocket握手等
        // 新token带不回客户端的场景）直接跳过——重签换缓存后无人领取新token，宽限期一过全端401掉线
        $lifetime = $arr['exp'] - $arr['iat'];
        $remaining = $arr['exp'] - time();
        if ($renew && !empty($arr['ren']) && $remaining < intdiv($lifetime, 2)) { // 最后一天阈值备用：min(86400, intdiv($lifetime, 2))
            $uid = $arr['userInfo']['id'] ?? 0;
            // 续期触发明细：iat/exp/now全量落日志，线上"刚登录就重签"类问题从此处可直接看出token真实年龄与时钟偏差
            // Log::info(sprintf('Token触发滑动续期：uid=%d，tag=%s，domain=%s，周期=%.1f小时，已用=%.1f小时，剩余=%.1f小时，iat=%d，exp=%d，now=%d', $uid, $tag, $arr['domain'], $lifetime / 3600, ($lifetime - $remaining) / 3600, $remaining / 3600, $arr['iat'], $arr['exp'], time()));
            // 重签沿用原token的签发选项：domain/httponly取token内声明（登录时写入），tag取当前校验上下文，
            // days按原token实际周期取整——domain回落当前host（API域名带api.前缀）下次校验必失败，
            // days回落config则多端配置不一致时续期周期漂移（刚续期又很快再次过半的连环重签）
            $newToken = self::issue($arr['userInfo'], [
                'renewable' => true,
                'days' => max(1, intdiv($lifetime, 86400)),
                'domain' => $arr['domain'],
                'tag' => $tag,
                'httponly' => !empty($arr['ho']),
            ]);
            if ($newToken === false) {
                Log::error('Token滑动续期签发失败：uid=' . $uid . '，tag=' . $tag);
                return false;
            }
            if (self::onceEnabled()) {
                // 签发成功后再补写宽限名单：issue分支会清宽限（新登录语义），先写会被自己的重签立即清掉；
                // 补写时缓存token已更新为新token，签发失败的短路分支不会误写宽限
                if(empty($cache_key)){
                    $cache_key = self::cacheKey($arr['userInfo'], $tag);
                }
                cache($cache_key . self::GRACE_SUFFIX, md5($token), self::GRACE_TTL);
            }
            // 新token带出双通道：cookie场景（后台）已由issue自动滚动；API场景（token经header携带、
            // 客户端自行存储，Set-Cookie不被消费）挂当前请求，由调用方经renewedToken()取回放进响应——
            // 挂request而非静态属性：与userInfo/zz_log_ids同理，Swoole常驻内存下静态属性会跨请求泄漏
            request()->zz_renewed_token = $newToken;
        }

        return $arr['userInfo'];
    }

    /**
     * 【生命周期：吊销】压制指定账号全部token（退出/禁用/改密/重置密码后调用）
     * 占位值不等于任何合法JWT，可在下次登录前持续压制该账号所有token；同时清除宽限名单，立即断掉重签中的旧token
     * @param array $userInfo 用户信息（须含id）
     * @return void
     */
    public static function revoke(array $userInfo): void
    {
        $cache_key = self::cacheKey($userInfo);
        cache($cache_key, self::REVOKED, self::REVOKE_TTL);
        cache($cache_key . self::GRACE_SUFFIX, null);
    }

    /**
     * 【生命周期：退出】吊销当前请求账号的登录态并清除本端cookie（退出登录专用便捷方法）
     * 服务端吊销必须先行：仅清cookie时泄露的token副本在下次登录前仍能通过单点校验
     * @param string|null $token API场景显式传入header携带的token（默认取cookie）
     * @return void
     */
    public static function logout(?string $token = null): void
    {
        // 退出校验关闭续期：随后revoke会覆盖单点缓存，先触发一轮重签纯属浪费缓存写入
        $userInfo = self::auth($token, null, null, false);
        if (!empty($userInfo['id'])) {
            // 整个userInfo原样传入（含user_type）：cacheKey带user_type维度，只传id会算出另一个key吊销不中
            self::revoke($userInfo);
        }
        self::clearCookie();
    }

    /**
     * 【生命周期：续期结果获取】本次请求是否触发了滑动续期重签，返回重签后的新token（API端专用）
     * cookie场景（后台）新token已自动滚动，无需关心本方法；
     * API场景（token由客户端存储并经header携带）必须在业务响应中将新token带回客户端
     * （响应头如X-Token-Renew或统一body字段均可），客户端替换本地token，宽限期(300秒)后旧token即401
     * 判断TokenService::auth为false时调用当前方法获取，比如：if(!TokenService::auth()){$newToken = TokenService::renewedToken();}
     * @return string|null 本次请求触发过续期返回新token，未触发返回null
     */
    public static function renewedToken(): ?string
    {
        return request()->zz_renewed_token ?: null;
    }

    /**
     * 清除登录cookie（禁用/改密等需要本端强制下线的场景配合revoke使用）
     * @param string|null $tag token标签名
     * @return void
     */
    public static function clearCookie(?string $tag = null): void
    {
        // think的cookie助手value传null即删除cookie
        cookie($tag ?: self::TAG, null);
    }

    /**
     * 单点登录缓存key（签发/校验/吊销共用，避免各处拼装不一致导致清错key）
     * 必须带user_type维度：管理员表(SystemAdmin)与员工表(AdvertEmployee)的id是两套独立自增序列，
     * id会撞号（如两表都有id=1），不带user_type则后台登录与API员工登录互相顶号掉线
     * @param array $userInfo 用户信息（id+user_type，与token内payload一致；缺失user_type的签发退化原格式）
     * @param string $tag token标签名
     * @return string
     */
    private static function cacheKey(array $userInfo,?string $tag = null): string
    {
        $cache_key = ($tag ?: self::TAG) . '_login_';
        if (!empty($userInfo['user_type'])) {
            $cache_key .= $userInfo['user_type'] . '_';
        }
        if (!empty($userInfo['id'])) {
            $cache_key .= $userInfo['id'];
        } else if (!empty($userInfo['username'])) {
            $cache_key .= $userInfo['username'];
        } else {
            $cache_key .= md5(json_encode($userInfo));
        }
        return $cache_key;
    }

    /**
     * JWT签名密钥（config/salt.php自动生成并轮换）
     * @return string 盐为空时签发与校验统一返回失败，避免用空串签名被轻易伪造
     */
    private static function secret(): string
    {
        $root = rtrim(root_path(), DIRECTORY_SEPARATOR);
        if (is_dir($root . DIRECTORY_SEPARATOR . 'config')) {
            $root .= DIRECTORY_SEPARATOR . 'config';
        }
        // 目录不存在时先创建（全新部署/自定义root_path场景）：否则写盐文件会静默失败，is_file永远为false
        // 导致每次调用都重新生成盐——签发与校验各持一盐，token必然互验失败
        if (!is_dir($root) && !@mkdir($root, 0755, true)) {
            return '';
        }
        $file = $root . DIRECTORY_SEPARATOR . 'salt.php';
        // 读盘原文解析而非include：include会命中opcache的旧编译缓存（重写盐后其他进程可能仍读到空文件旧内容，
        // 各进程用盐不一致互踢下线），且文件半截损坏时include抛ParseError；原文解析两个问题都规避
        [$salt, $salt_path] = self::parseSaltFile(is_file($file) ? (string)@file_get_contents($file) : '');
        $salt_invalid = $salt === '';
        // /cygdrive路径（cygwin环境）不做路径比对，维持原有兼容逻辑
        $path_mismatch = !$salt_invalid && (stripos($root, "/cygdrive/") === false && $salt_path !== $root);
        // 常态快路径：盐有效且路径一致直接返回，不生成、不写盘、无任何锁——swoole协程内禁止阻塞flock长锁：
        // 持锁协程一旦在cache等IO上让出，等锁请求阻塞等待会冻结整个事件循环，全站请求拿不到盐集体掉登录
        if (!$salt_invalid && !$path_mismatch) {
            return $salt;
        }
        // 路径变更触发的轮换沿用节流：同一时间只能修改一次，防止个别环境路径比对恒不相等时每请求轮换盐造成全量下线
        if ($path_mismatch && cache('zz_salt_check')) {
            return $salt;
        }
        $new_salt = rand_str(32, true);
        // LOCK_EX原子写替代手工flock：内核级短锁只覆盖单次write，无协程死锁风险；并发进程各自原子写完后
        // 统一以盘上最终值为准——后写者胜出，先写者重读后放弃自己的盐改用盘上盐，全体收敛到同一盐
        if (@file_put_contents($file, "<?php \r\nreturn [\r\n\t'salt' => '{$new_salt}',\r\n\t'salt_path' => '{$root}'\r\n];", LOCK_EX) === false) {
            return $salt;
        }
        if ($path_mismatch) {
            cache('zz_salt_check', time());
        }
        // 写后重读采用盘上最终值，保证本次签发与后续校验用盐一致（仅"重读到盘"与"后写覆盖"毫秒级重叠时
        // 存在单次不一致残留，仅首次部署瞬时窗口，用户重登一次即自愈）
        [$final_salt] = self::parseSaltFile((string)@file_get_contents($file));
        return $final_salt !== '' ? $final_salt : $new_salt;
    }

    /**
     * 从盐文件原文提取salt与salt_path（正则提取，不执行文件、不依赖opcache缓存）
     * @param string $content 盐文件原文
     * @return array [salt, salt_path]，未提取到时对应项为空串
     */
    private static function parseSaltFile(string $content): array
    {
        $salt = '';
        $salt_path = '';
        if (preg_match("/'salt'\s*=>\s*'([^']*)'/", $content, $m)) {
            $salt = $m[1];
        }
        if (preg_match("/'salt_path'\s*=>\s*'([^']*)'/", $content, $m)) {
            $salt_path = $m[1];
        }
        return [$salt, $salt_path];
    }

    /**
     * 是否启用单点互斥（同一账号后一次登录使之前签发的token全部失效）
     * @return bool
     */
    private static function onceEnabled(): bool
    {
        return (bool)env('zz.single_login', true);
    }

    /**
     * 滑动续期周期天数
     * @return int 配置非法（0/负数）时回退默认7天：直接采用会把token签成立即过期，用户登录即被踢
     */
    private static function renewExpiresDays(): int
    {
        $days = (int)env('zz.renew_expires_days', 7);
        return $days > 0 ? $days : 7;
    }

    /**
     * 写登录cookie（签发与滑动续期重签共用）
     * @param string $token
     * @param int $expire 过期时间戳
     * @param bool $httponly 禁止JS读取
     * @param string|null $tag token标签名
     * @return void
     */
    private static function setCookie(string $token, int $expire, bool $httponly, ?string $tag = null): void
    {
        // headers已发送时setcookie必然失败并抛警告级异常，跳过避免误伤（CLI/长输出场景），token仍正常返回；
        // httponly禁止JS读取：前端无任何读取zz_token的脚本，登录态只能经HTTP请求自动携带，压缩XSS窃取token的面；
        // samesite=Lax防跨站CSRF携带（顶级导航GET不受影响）；secure随是否HTTPS（HTTP本地环境不设以免cookie丢失）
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
