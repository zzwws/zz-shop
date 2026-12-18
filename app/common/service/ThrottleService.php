<?php

namespace app\common\service;

use think\facade\Cache;

/**
 * 凭据失败限流（游客查单与会员登录共用）：原子预占计数，超预算直接拒绝
 * 并发正确性：reserve() 在返回前完成"计数+1 并与预算比较"，同键并发尝试各自拿到
 * 递增序号，序号超过预算的尝试必然被拒——check-then-act 的竞态窗口不存在。
 * 空间上界：file 驱动用固定数量的分片桶（每分片一个文件），键只决定落桶，不新建文件；
 * 桶内条目过期即被后续写入挤出，文件数量恒定，任意输入不会撑大存储。
 * 驱动异常不降级放行：凭据端点失败关闭（fail-closed），异常原样上抛由入口统一处理。
 * 计数键由调用方传入摘要（sha256），本类不记录键内容，凭证原文不落缓存与日志。
 */
class ThrottleService
{
    /**
     * Redis 原子预占脚本：计数与窗口标记存在同一个 HASH 中（c=计数，w=窗口到期时间戳），
     * 返回 [计数, 窗口标记]。窗口标记随键一起过期，release 原子比对标记后才退回，
     * 旧窗口的成功请求绝不会扣减新窗口的计数。
     */
    private const REDIS_RESERVE_SCRIPT = "local n = redis.call('HINCRBY', KEYS[1], 'c', 1) if n == 1 then redis.call('HSET', KEYS[1], 'g', ARGV[2]) redis.call('EXPIRE', KEYS[1], ARGV[1]) end return {n, redis.call('HGET', KEYS[1], 'g')}";

    /** file 分片桶数量：文件数恒定，空间上界与桶内条目数无关 */
    private const FILE_SHARDS = 256;

    /** file 单个分片桶内保留的最大条目数：桶满时拒绝新键（不淘汰活跃条目），保证存储有硬上界 */
    private const FILE_SHARD_SLOTS = 64;

    /** Redis 原子退回脚本：世代标记一致才 HINCRBY -1；计数归零删除键，标记不符不动计数 */
    private const REDIS_RELEASE_SCRIPT = "if redis.call('EXISTS', KEYS[1]) == 0 then return 0 end if redis.call('HGET', KEYS[1], 'g') ~= ARGV[1] then return -1 end local n = redis.call('HINCRBY', KEYS[1], 'c', -1) if n <= 0 then redis.call('DEL', KEYS[1]) end return n";

    /** 计数键的 Redis 存储结构版本后缀：旧版为裸整数计数，HASH 需要独立键名避免 WRONGTYPE */
    private const REDIS_KEY_VERSION = 'v2';

    /**
     * 原子预占一次尝试，返回本次预所属的窗口标记
     * @param string $key 计数键（业务前缀+摘要，不含明文凭证）
     * @param int $limit 窗口内允许的最大尝试次数
     * @param int $ttl 窗口秒数（首次预占开始计时）
     * @return int 窗口标记（>0，须原样传给 release）；0=超预算直接拒绝
     */
    public static function reserve(string $key, int $limit, int $ttl): int
    {
        if ($limit < 1 || $ttl < 1) {
            // 配置错误按最严处理：不允许任何尝试，避免错误配置变成无限制。
            return 0;
        }
        $type = self::driverType();
        $result = $type === 'redis' ? self::redisReserve($key, $ttl)
            : ($type === 'file' ? self::fileReserve($key, $ttl) : self::storeReserve($key, $ttl));
        // 预占结果必须是正整数序号：0/false 等异常值说明驱动返回不可信，保守拒绝（fail-closed）。
        if ($result[0] < 1) {
            throw new \RuntimeException('限流计数返回异常');
        }
        return $result[0] <= $limit ? $result[1] : 0;
    }

    /**
     * 原子退回一次预占（计数-1，不低于0）：凭据校验成功后调用。
     * 与 clear 的区别：只撤销本次成功尝试占用的额度，不清理同键上其他失败尝试的计数，
     * 避免攻击者借一次成功把同IP/同订单维度上积累的失败预算一并抵销。
     * 窗口严格性：仅当键上的窗口标记与 reserve 返回的标记一致时才退回——
     * 本次的窗口若已过期并被其他请求开创新窗口，旧标记比对失败，绝不扣减新窗口预算。
     * @param string $key 计数键
     * @param int $token reserve 返回的窗口标记
     * @return void
     */
    public static function release(string $key, int $token): void
    {
        if ($token <= 0) {
            // 无有效标记（超预算被拒的调用或通用驱动不支持退回）：不做任何退回，保守不放大预算。
            return;
        }
        $type = self::driverType();
        if ($type === 'redis') {
            $store = Cache::store();
            $handler = $store->handler();
            // reserve/release/clear 三处统一走同一版本化键名（见 self::redisKey）。
            $name = self::redisKey($store, $key);
            if ($handler instanceof \Redis) {
                $handler->eval(self::REDIS_RELEASE_SCRIPT, [$name, (string)$token], 1);
                return;
            }
            if ($handler instanceof \Predis\Client) {
                $handler->eval(self::REDIS_RELEASE_SCRIPT, 1, $name, (string)$token);
                return;
            }
            throw new \RuntimeException('限流不支持当前 Redis 客户端');
        }
        if ($type === 'file') {
            self::fileRelease($key, $token);
            return;
        }
        // 通用驱动无法原子携带窗口标记（inc 只有裸整数）：不退回，宁可额度偏紧也不跨窗口错扣。
    }

    /**
     * 清零计数（凭据校验通过后释放该维度的失败额度）
     * @param string $key 计数键
     * @return void
     */
    public static function clear(string $key): void
    {
        if (self::driverType() === 'file') {
            self::fileWrite(self::shardPath($key), self::shardSlot($key));
            return;
        }
        if (self::driverType() === 'redis') {
            $store = Cache::store();
            $store->handler()->del(self::redisKey($store, $key));
            return;
        }
        Cache::store()->delete($key);
    }

    /**
     * Redis 计数键名：业务键 + 存储结构版本后缀
     * （旧版本为裸整数计数，HASH 结构必须用独立键名，否则旧整数键会触发 WRONGTYPE）
     * @param object $store Think 缓存驱动实例
     * @param string $key 业务计数键
     * @return string 带驱动前缀的最终 Redis 键名
     */
    private static function redisKey(object $store, string $key): string
    {
        return $store->getCacheKey($key . ':' . self::REDIS_KEY_VERSION);
    }

    /**
     * 当前默认缓存驱动类型（小写），限流按驱动选择原子实现
     * @return string
     */
    private static function driverType(): string
    {
        $store = (string)Cache::getDefaultDriver();
        return strtolower((string)config('cache.stores.' . $store . '.type', 'file'));
    }

    /**
     * Redis 原子预占：Lua 内 INCR + 首次 EXPIRE
     * phpredis 与 Predis 的 eval 参数顺序不同，按句柄类型分别调用；
     * 其他客户端抛异常，不静默降级为放行。
     * @param string $key 计数键
     * @param int $ttl 窗口秒数
     * @return int 预占后的序号
     */
    private static function redisReserve(string $key, int $ttl): array
    {
        $store = Cache::store();
        $handler = $store->handler();
        // 缓存驱动自带前缀，走原生命令须拼上；reserve/release/clear 三处统一走同一版本化键名。
        $name = self::redisKey($store, $key);
        // 窗口世代标记 = 首次预占时的随机整数（不依赖时间戳：同秒重建、节点时钟偏差或
        // TTL 切换都可能使时间戳相等），同一窗口内所有预占拿到同一标记，
        // 窗口过期后新预占拿到新标记，release 比对标记即可区分新旧窗口。
        $generation = random_int(1, PHP_INT_MAX);
        if ($handler instanceof \Redis) {
            $out = $handler->eval(self::REDIS_RESERVE_SCRIPT, [$name, $ttl, $generation], 1);
            return [(int)$out[0], (int)$out[1]];
        }
        if ($handler instanceof \Predis\Client) {
            $out = $handler->eval(self::REDIS_RESERVE_SCRIPT, 1, $name, $ttl, $generation);
            return [(int)$out[0], (int)$out[1]];
        }
        throw new \RuntimeException('限流不支持当前 Redis 客户端');
    }

    /**
     * file 驱动原子预占：分片桶文件 flock 排他锁内读改写
     * @param string $key 计数键
     * @param int $ttl 窗口秒数
     * @return int 预占后的序号
     */
    private static function fileReserve(string $key, int $ttl): array
    {
        $path = self::shardPath($key);
        $lock = @fopen($path . '.lock', 'c');
        if (!$lock) {
            throw new \RuntimeException('无法打开限流分片锁');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new \RuntimeException('无法获取限流分片锁');
            }
            $now = time();
            $entries = self::decodeShard($path);
            $slot = self::shardSlot($key);
            $entry = $entries[$slot] ?? null;
            $isNew = !is_array($entry) || ($entry['expires_at'] ?? 0) <= $now;
            // 桶已满时不淘汰未过期的活跃条目（删除会让被限目标重新获得预算）：
            // 新键等下一次过期腾位，已有键的计数不受影响。
            if ($isNew && count($entries) >= self::FILE_SHARD_SLOTS) {
                $living = array_filter($entries, static fn(array $item): bool => ($item['expires_at'] ?? 0) > $now);
                if (count($living) >= self::FILE_SHARD_SLOTS) {
                    throw new \RuntimeException('限流分片已满');
                }
            }
            // 条目不存在或已过期：重新开始计数（过期条目被同槽新数据挤出，桶内条目数有界）。
            if ($isNew) {
                $entry = ['count' => 0, 'expires_at' => $now + $ttl];
            }
            $entry['count']++;
            $entries[$slot] = $entry;
            // 清理过期条目：桶内条目数有界，清理成本摊销在各次写入中。
            $entries = array_filter($entries, static fn(array $item): bool => ($item['expires_at'] ?? 0) > $now);
            $entries[$slot] = $entry;
            // 锁内覆盖写并同步落盘：防半写（读端读到截断的 JSON 按"读失败"保守拒绝，写端不应制造半写）。
            if (file_put_contents($path, json_encode($entries), LOCK_EX) !== strlen(json_encode($entries))) {
                throw new \RuntimeException('无法写入限流分片');
            }
            // 窗口标记 = 本条目的绝对到期时间戳：过期后新预占拿到新标记，release 比对防止跨窗口退回。
            return [(int)$entry['count'], (int)$entry['expires_at']];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * file 驱动原子退回：锁内本槽计数-1（不低于0），条目仍保留（额度语义：成功后归还本次预占）。
     * @param string $key 计数键
     * @return void
     */
    private static function fileRelease(string $key, int $token): void
    {
        $path = self::shardPath($key);
        $lock = @fopen($path . '.lock', 'c');
        if (!$lock) {
            throw new \RuntimeException('无法打开限流分片锁');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new \RuntimeException('无法获取限流分片锁');
            }
            $entries = self::decodeShard($path);
            $slot = self::shardSlot($key);
            // 窗口标记比对：条目不存在、已过期或标记与 reserve 时不同（旧窗口已被新窗口顶替）
            // 一律不退回，防止旧成功请求扣减新窗口预算。
            if (!isset($entries[$slot]) || !is_array($entries[$slot])
                || (int)($entries[$slot]['expires_at'] ?? 0) !== $token) {
                return;
            }
            $entries[$slot]['count'] = max(0, (int)$entries[$slot]['count'] - 1);
            if ((int)$entries[$slot]['count'] === 0) {
                unset($entries[$slot]); // 计数归零移除条目，为后续键腾槽位
            }
            $content = json_encode($entries);
            if (file_put_contents($path, $content, LOCK_EX) !== strlen($content)) {
                throw new \RuntimeException('无法写入限流分片');
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * file 驱动清零：锁内写回去掉本槽后的整桶；写失败保留原数据（宁可额度残留也不误清）。
     * @param string $path 分片文件路径
     * @param string $slot 槽位（键摘要前16位）
     * @return void
     */
    private static function fileWrite(string $path, string $slot): void
    {
        $lock = @fopen($path . '.lock', 'c');
        if (!$lock) {
            return;
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                return;
            }
            $entries = self::decodeShard($path);
            // 清零即从桶中移除本槽；顺手丢弃过期条目。
            unset($entries[$slot]);
            $entries = array_filter($entries, static fn(array $item): bool => ($item['expires_at'] ?? 0) > time());
            file_put_contents($path, json_encode($entries), LOCK_EX);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * 非 Redis/file 驱动的通用预占：用驱动自带自增（原子），序号1时补窗口过期
     * @param string $key 计数键
     * @param int $ttl 窗口秒数
     * @return int 预占后的序号
     */
    private static function storeReserve(string $key, int $ttl): array
    {
        $store = Cache::store();
        $count = (int)$store->inc($key);
        if ($count === 1) {
            $store->set($key, $count, $ttl);
        }
        // 通用驱动只有裸整数计数，无法携带窗口标记（token=0），release 侧不退回：
        // 预算按"固定总尝试窗"口径生效（宁可偏紧也不跨窗口错扣）。
        return [max(1, $count), 0];
    }

    /**
     * 分片文件路径：键摘要定桶，256 个文件固定，目录不存在时创建
     * @param string $key 计数键
     * @return string
     */
    private static function shardPath(string $key): string
    {
        $dir = (string)config('cache.stores.file.path', '');
        if ($dir === '') {
            $dir = runtime_path('cache');
        }
        $dir = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'throttle';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('无法创建限流分片目录');
        }
        $digest = hash('sha256', $key);
        return $dir . DIRECTORY_SEPARATOR . 'shard_' . hexdec(substr($digest, 0, 2)) % self::FILE_SHARDS;
    }

    /**
     * 键在分片桶内的槽位：摘要前16位，与键内容一一对应（键本身已是摘要）
     * @param string $key 计数键
     * @return string
     */
    private static function shardSlot(string $key): string
    {
        return substr(hash('sha256', $key), 0, 16);
    }

    /**
     * 读取分片桶内容：文件缺失按空桶；存在但读不出或 JSON 损坏属于异常状态，
     * 按"计数不可信"抛错（fail-closed），不能当成空桶重置被限目标的预算。
     * @param string $path 分片文件路径
     * @return array<string,array<string,int>>
     */
    private static function decodeShard(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException('限流分片读取失败');
        }
        if (trim($raw) === '') {
            // 空文件视为尚未写入的有效空桶（首次写盘中断的中间态），可安全重建。
            return [];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new \RuntimeException('限流分片内容损坏');
        }
        return $data;
    }
}
