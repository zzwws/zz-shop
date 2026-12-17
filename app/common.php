<?php
// 应用公共文件

/**
 * 获取网站设置信息
 * @param string $name
 * @return string
 */
function get_setting($name)
{
    $value = \app\common\model\SystemConfig::cacheAlways('zz_system_config_' . $name, 3600 * 24, 'zz_system_config')->where('k', $name)->value('v');
    return $value;
}

/**
 * 设置网站设置信息
 * @param string $name
 * @param string $value
 * @return void
 */
function set_setting($name, $value)
{
    \app\common\model\SystemConfig::cacheAlways('zz_system_config_' . $name, 3600 * 24, 'zz_system_config')->where('k', $name)->update(['v' => $value]);
}

/**
 * 按存储方式拼接上传文件的访问地址（云端=访问域名+保存路径+通用相对路径，本地=站点相对路径）
 * 数据统一存通用相对路径（storage/开头，不含保存路径前缀），更换域名/切换存储只需调整后台设置，已存数据无需改动
 * @param string $path 通用相对路径（如 storage/common/20250828/xxx.jpg），兼容历史完整URL原样返回，默认返回上传文件访问前缀
 * @param int|string|null $uploadType 存储方式：0本地 1七牛云 2腾讯云 3阿里云，默认取后台当前设置
 * @return string
 */
function zz_file_url($path = '', $uploadType = null)
{
    //系统自带的文件要排除原样返回（common.js里的zzBuildFileUrl同步修改）
    $excludePath = ['/static/admin/images/head.jpg','/static/admin/images/logo.png','/favicon.ico'];
    if(in_array($path,$excludePath)){
        return $path;
    }

    $path = trim($path);
    // 历史未迁移的完整URL原样返回
    if (preg_match('/^https?:\/\//i', $path)) {
        return $path;
    }
    if ($uploadType === null) {
        $uploadType = get_setting('upload_type');
    }
    $path = ltrim($path, '/');
    if ($uploadType == 1) {
        return \app\common\service\UploadService::buildDomainUrl('qnoss_domain', \app\common\service\UploadService::savePathByType(1) . '/' . $path) ?: '/' . $path;
    } else if ($uploadType == 2) {
        return \app\common\service\UploadService::buildDomainUrl('txcos_domain', \app\common\service\UploadService::savePathByType(2) . '/' . $path) ?: '/' . $path;
    } else if ($uploadType == 3) {
        return \app\common\service\UploadService::buildDomainUrl('alioss_domain', \app\common\service\UploadService::savePathByType(3) . '/' . $path) ?: '/' . $path;
    }
    // 本地存储：站点内相对路径
    return '/' . $path;
}

/**
 * 获取磁盘大小
 * @param string $total
 * @return string
 * 当前磁盘的总容量：get_disk_total(disk_total_space('.'));
 * 当前磁盘的剩余空间：get_disk_total(disk_free_space('.'));
 */
function get_disk_total($total)
{
    $config = [
        '3' => 'GB',
        '2' => 'MB',
        '1' => 'KB'
    ];
    foreach ($config as $key => $value) {
        if ($total > pow(1024, $key)) {
            return round($total / pow(1024, $key)) . $value;
        }
        return $total . 'B';
    }
}

/**
 * 生成随机字符串
 * @param int $num
 * @param bool $special
 * @return string
 */
function rand_str($num = 6, $special = false)
{
    $str = 'abcedfghjkmnpqrstuvwxyzABCEDFGHJKMNPQRSTUVWXYZ0123456789';
    if ($special) {
        $str .= '!@#$%^&*';
    }
    if (strlen($str) < $num) {
        $str = $str . $str;
    }
    // 密码学安全随机逐字符选取：str_shuffle底层为非CSPRNG，本函数用于生成登录盐等安全凭证不可降级
    $max = strlen($str) - 1;
    $result = '';
    for ($i = 0; $i < $num; $i++) {
        $result .= $str[random_int(0, $max)];
    }
    return $result;
}

/**
 * 文件地址/路径净化（入库前调用，防存储型XSS与路径注入）
 * 场景：头像等由用户提交的文件地址会渲染进img标签属性，引号/尖括号可逃逸属性注入脚本，
 *      ../与反斜杠则可能被后续删除/覆盖逻辑用作路径穿越
 * @param string $path 待净化的文件路径或URL（如 storage/common/x.jpg、https://cdn.x.com/a.png）
 * @return string 合法原样返回，非法返回空串（调用方按空值走默认资源）
 */
function zz_safe_file_path($path)
{
    $path = trim((string)$path);
    if ($path === '') {
        return '';
    }
    // 完整URL：允许协议与常见URL字符，禁止空白、引号、尖括号、反引号、反斜杠等可逃逸HTML属性的字符
    if (preg_match('/^https?:\/\//i', $path)) {
        return preg_match('/^https?:\/\/[a-zA-Z0-9\-_.~\/:?#\[\]@!$&()*+,;=%]+$/', $path) ? $path : '';
    }
    // 相对路径：仅允许路径安全字符，且禁止..穿越与反斜杠（Windows目录分隔符）
    if (strpos($path, '\\') !== false || strpos($path, '..') !== false) {
        return '';
    }
    return preg_match('/^[a-zA-Z0-9\-_.\/]+$/', $path) ? $path : '';
}

/**
 * 获取ip地址
 * @param $ipv6 是否包含ipv6，为false是，ipv6则会为0.0.0.0
 * @return string
 */
function get_real_ip($ipv6 = false)
{
    $realip = '';
    $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '';
    // 仅当CDN启用且直连IP（REMOTE_ADDR）命中后台配置的可信回源网段时才采信X-Forwarded-For：
    // 否则任何客户端都可伪造XFF冒充白名单IP，绕过IP白名单与登录限流
    if (\app\common\service\CdnService::isEnable() && \app\common\service\CdnService::isTrustedProxy($remoteAddr) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $arr = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        foreach ($arr as $ip) {
            $ip = trim($ip);
            if ($ip != 'unknown' && filter_var($ip, FILTER_VALIDATE_IP)) {
                $realip = $ip;
                break;
            }
        }
    }
    if ($realip === '' && $remoteAddr !== '') {
        $realip = $remoteAddr;
    }

    if (!$ipv6) {
        preg_match("/[\d\.]{7,15}/", $realip, $onlineip);
        $realip = !empty($onlineip[0]) ? $onlineip[0] : '0.0.0.0';
    }
    return $realip;
}

/**
 * 获取链接中唯一性，用于搜索查找
 * @param string $link 需要处理的链接
 * @param string $wzLink 赋值完整链接，不带参数
 * @return string 返回唯一链接
 */
function get_link($link, &$wzLink = '')
{
    if (!$link) {
        return;
    }
    $oLink = $link;
    $url = parse_url($link);
    if (empty($url['scheme'])) {
        $url = parse_url('http://' . $link);
    }
    $link = $url['host'];
    if (!empty($url['port'])) {
        $link .= ':' . $url['port'];
    }
    if (!empty($url['path'])) {
        $link .= $url['path'];
    }
    $link = rtrim(str_replace(" ", '', $link), '/');
    if (!(!empty($url['path']) && strpos($url['path'], '/') !== false && strpos($url['path'], '.') !== false)) {
        $link .= '/';
    }
    if (strpos($oLink, '*') !== false) {
        $link = rtrim($link, '/');
    }
    $wzLink = $url['scheme'] . '://' . $link;
    return $link;
}

/**
 * curl获取数据
 *
 * @param string $url 链接
 * @param string|array $post post提交的数据
 * @param string $cookie 模拟cookie
 * @param string $referer 来源地址
 * @param string $proxy 模拟ip或者代理ip，格式为ip:port:user:password
 * @param integer $header 1显示请求头,0不显示
 * @param string $userAgent 模拟用户浏览器信息
 * @param array $httpheader 模拟请求头
 * @param int $timeout 超时时间
 * @param int $redirect 获取重定向页面，0不获取重定向，1获取重定向
 * @return string|array 返回页面数据
 */
function get_curl($url, $post = '', $cookie = '', $referer = '', $proxy = '', $header = 0, $userAgent = '', $httpheader = [], $timeout = 10, $redirect = 1)
{
    $curl = curl_init();
    // 配置curl中的http协议->可配置的荐可以查PHP手册中的curl_  
    curl_setopt($curl, CURLOPT_URL, $url);
    if ($post) {
        // POST数据
        curl_setopt($curl, CURLOPT_POST, 1);
        // 把post的变量加上
        if (is_array($post)) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($post));
        } else {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $post);
        }
        if (is_string($post) && $arr = json_decode($post, true)) {
            if (is_array($arr)) {
                $httpheader[] = 'Content-Type: application/json; charset=utf-8';
                $httpheader[] = 'Content-Length: ' . strlen($post);
            }
        }
    }
    if ($referer) {
        $httpheader[] = 'Referer: ' . $referer; //模拟来路
        $httpheader[] = 'Origin: ' . $referer;
    } else {
        $httpheader[] = 'Referer: ' . $url; //模拟来路
        $httpheader[] = 'Origin: ' . $url;
    }
    if ($cookie) {
        $httpheader[] = 'Cookie: ' . $cookie; //模拟cookie
    }
    if ($proxy) {
        $proxy = explode(':', $proxy);
        if (!empty($proxy[1])) {
            curl_setopt($curl, CURLOPT_PROXY, $proxy[0]); //代理服务器地址
            curl_setopt($curl, CURLOPT_PROXYPORT, $proxy[1]); //代理服务器端口
            if(!empty($proxy[2]) && !empty($proxy[3])) {
                curl_setopt($curl, CURLOPT_PROXYUSERPWD, $proxy[2].':'.$proxy[3]); // 用户名:密码
                curl_setopt($curl, CURLOPT_PROXYAUTH, CURLAUTH_BASIC); // 认证方式（可选）
            }
        }
        $httpheader[] = 'X-FORWARDED-FOR: ' . $proxy[0]; //模拟ip
        $httpheader[] = 'CLIENT-IP: ' . $proxy[0]; //模拟ip
    } else {
        if (!empty($_SERVER['REMOTE_ADDR'])) {
            $client_ip = $_SERVER['REMOTE_ADDR'];
        }else{
            $client_ip = request()->ip();
        }
        $httpheader[] = 'X-FORWARDED-FOR: ' . $client_ip; //模拟ip
        $httpheader[] = 'CLIENT-IP: ' . $client_ip; //模拟ip
    }
    if ($header) {
        curl_setopt($curl, CURLOPT_HEADER, TRUE); //获取响应头信息
    }
    if ($userAgent) {
        $httpheader[] = 'User-Agent: ' . $userAgent; //模拟用户浏览器信息 
    } else {
        $httpheader[] = 'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/125.0.0.0 Safari/537.36';
    }
    $parseUrl = parse_url($url);
    if (!empty($parseUrl['host'])) {
        $host = 'Host: ' . $parseUrl['host'];
        if (!empty($parseUrl['port'])) {
            $host .= ':' . $parseUrl['port'];
        }
        $httpheader[] = $host;
    }
    curl_setopt($curl, CURLOPT_HTTPHEADER, $httpheader); //模拟请求头
    curl_setopt($curl, CURLOPT_TIMEOUT, $timeout); //只需要设置一个秒的数量就可以  
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1); //返回字符串，而非直接输出到屏幕上
    curl_setopt($curl, CURLOPT_FOLLOWLOCATION, $redirect); //跟踪爬取重定向页面
    if(stripos($url,'https') !== false){
        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, true);// 验证证书签发者
        curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, 2);// 验证证书持有者
    }else{
        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, false);
    }
    curl_setopt($curl, CURLOPT_ENCODING, ''); //解决网页乱码问题
    // 执行这个请求  
    $ret = curl_exec($curl);
    if ($header) {
        $headerSize = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
        $header = substr($ret, 0, $headerSize);
        $body = substr($ret, $headerSize);
        $ret = array();
        $ret['header'] = $header;
        $ret['body'] = $body;
    }
    curl_close($curl);
    return $ret;
}

/**
 * 压缩图片
 * @param string $im 源图片路径
 * @param true|false
 */
function resize_image($im)
{
    $file = $im;
    if (!is_file($file)) {
        return false;
    }
    $img = getimagesize($im);
    switch ($img[2]) {
        case 1:
            $im = @imagecreatefromgif($im);
            break;
        case 2:
            $im = @imagecreatefromjpeg($im);
            break;
        case 3:
            $im = @imagecreatefrompng($im);
            break;
        case 6:
            $im = @imagecreatefrombmp($im);
            break;
        case 18:
            $im = @imagecreatefromwebp($im);
            break;
        default:
            $im = '';
            break;
    }
    if ($im) {
        imagesavealpha($im, true);
        $res = imagewebp($im, $file);
        imagedestroy($im);
        if (!$res) {
            return false;
        }
    } else {
        return false;
    }
    return true;
}

/**
 * 清空/删除 文件夹
 * @param string $dirname 文件夹路径
 * @param bool $self 是否删除当前文件夹
 * @return bool
 */
function do_rmdir($dirname, $self = true)
{
    if (!file_exists($dirname)) {
        return false;
    }
    if (is_file($dirname) || is_link($dirname)) {
        return unlink($dirname);
    }
    $dir = dir($dirname);
    if ($dir) {
        while (false !== $entry = $dir->read()) {
            if ($entry == '.' || $entry == '..') {
                continue;
            }
            do_rmdir($dirname . '/' . $entry);
        }
    }
    $dir->close();
    $self && rmdir($dirname);
}

/**
 * 正则取链接参数值
 * @param string $link 链接
 * @param string $key 需要取的参数
 * @return string
 */
function get_param_value($link, $key)
{
    // key参与正则拼接，preg_quote防止key含正则元字符引发的匹配异常
    $key = preg_quote((string)$key, '/');
    preg_match('/' . $key . '=(.*?)&/i', $link, $arr);
    if (empty($arr[1])) {
        preg_match('/' . $key . '=(.*)/i', $link, $arr);
    }
    return !empty($arr[1]) ? $arr[1] : '';
}

/**
 * 二位数组重新组合数据
 * @param $array
 * @param $key
 * @return array
 */
function array_format_key($array, $key)
{
    $newArray = [];
    foreach ($array as $vo) {
        $newArray[$vo[$key]] = $vo;
    }
    return $newArray;
}

/**
 * xml转数组
 * @param string $xml xml数据
 * @return array 
 */
function xml_array($xml)
{
    try {
        // 使用内部错误处理
        libxml_use_internal_errors(true);
        libxml_clear_errors();
        
        // 防止XXE攻击的安全选项（兼容新版PHP）
        $xmlOptions = LIBXML_NOCDATA | LIBXML_NOENT | LIBXML_NONET;
        
        // 对于PHP 8.0+，libxml_disable_entity_loader已弃用，使用LIBXML_NOENT选项
        if (PHP_VERSION_ID < 80000) {
            // PHP 7.x 兼容性
            $previousValue = libxml_disable_entity_loader(true);
        }
        
        $xmlstring = simplexml_load_string($xml, 'SimpleXMLElement', $xmlOptions);
        
        if ($xmlstring === false) {
            $errors = libxml_get_errors();
            $errorMsg = 'XML解析失败';
            if (!empty($errors)) {
                $errorMsg .= ': ' . $errors[0]->message;
            }
            throw new \Exception($errorMsg);
        }
        
        $val = json_decode(json_encode($xmlstring), true);
        return $val;
        
    } catch (\Exception $e) {
        // 记录错误日志
        error_log('xml_array function error: ' . $e->getMessage());
        return false;
    } finally {
        // 恢复错误处理
        libxml_use_internal_errors(false);
        
        // 恢复libxml_disable_entity_loader设置（仅PHP 7.x）
        if (PHP_VERSION_ID < 80000 && isset($previousValue)) {
            libxml_disable_entity_loader($previousValue);
        }
    }
}

/**
 * 数组转xml
 * @param array $data 
 * @return string
 */
function array_xml($data)
{
    if (!is_array($data) || count($data) <= 0) {
        return false;
    }
    $xml = "<xml>";
    foreach ($data as $key => $val) {
        if (is_numeric($val)) {
            $xml .= "<" . $key . ">" . $val . "</" . $key . ">";
        } else {
            $xml .= "<" . $key . "><![CDATA[" . $val . "]]></" . $key . ">";
        }
    }
    $xml .= "</xml>";
    return $xml;
}

/**
 * 添加日志（自动采集请求标题、路由、请求数据、系统、浏览器、设备）
 * @param string $content 内容
 * @param int $uid 用户id，默认取request()->userInfo['id']
 * @param string $title 请求标题，默认跟内容一致
 * @return true|false
 */
function add_log($content, $uid = 0,$title = '')
{
    if (!$uid) {
        $uid = request()->userInfo['id'] ?? 0;
    }
    $request = request();
    $ua = parse_user_agent();
    // 请求数据脱敏后转JSON，超长截断：固定字段 + 密钥/密码类字段按名称匹配（如配置里的qnoss_secret_key），避免密钥明文进日志
    $param = $request->param();
    foreach ($param as $k => $v) {
        if (in_array($k, ['password', 'repassword', 'old_password', 'new_password', 'captcha', 'code', 'totp_code'])
            || (is_string($k) && preg_match('/password|passwd|secret|_key|_token/i', $k))) {
            $param[$k] = '***';
        }
    }
    $requestData = json_encode($param, JSON_UNESCAPED_UNICODE);
    if (strlen($requestData) > 4096) {
        $requestData = mb_substr($requestData, 0, 4000) . '...';
    }
    // 获取原始IP（可能是IPv4或IPv6）：IPv4转数字存ip字段，IPv6原样存ip_v6字段
    $ip = get_real_ip(true);
    $ipv6 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? '' : $ip;
    $res = \app\common\model\SystemLog::create([
        'uid' => $uid,
        'content' => $content,
        'title' => $title ?: $content,
        'ip' => $ipv6 ? 0 : sprintf('%u', ip2long($ip)),
        'ip_v6' => $ipv6,
        'os' => $ua['os'],
        'browser' => $ua['browser'],
        'equipment' => $ua['equipment'],
        'route_type' => strtoupper($request->method()),
        'route_url' => mb_substr($request->url(), 0, 250),
        'request_data' => $requestData,
    ]);
    if ($res) {
        // 日志id挂到当前请求，响应结束后由HttpEnd事件回写回调数据
        $ids = $request->zz_log_ids ?: [];
        $ids[] = $res->id;
        $request->zz_log_ids = $ids;
        return true;
    } else {
        return false;
    }
}

/**
 * 解析user_agent获取系统、浏览器、设备
 * @param string $ua 可选，默认取当前请求的HTTP_USER_AGENT
 * @return array ['os'=>系统, 'browser'=>浏览器, 'equipment'=>设备]
 */
function parse_user_agent($ua = '')
{
    $ua = $ua ?: ($_SERVER['HTTP_USER_AGENT'] ?? '');
    $os = '其他';
    $browser = '其他';
    $equipment = 'PC';
    // 浏览器判断（顺序敏感：先特殊标识后通用内核）
    if (stripos($ua, 'MicroMessenger') !== false) {
        $browser = '微信';
    } else if (stripos($ua, 'Edg/') !== false) {
        $browser = 'Edge';
    } else if (stripos($ua, 'OPR/') !== false) {
        $browser = 'Opera';
    } else if (stripos($ua, 'Firefox/') !== false) {
        $browser = 'Firefox';
    } else if (stripos($ua, 'Chrome/') !== false) {
        $browser = 'Chrome';
    } else if (stripos($ua, 'Safari/') !== false) {
        $browser = 'Safari';
    } else if (stripos($ua, 'MSIE') !== false || stripos($ua, 'Trident/') !== false) {
        $browser = 'IE';
    } else if (stripos($ua, 'curl/') === 0) {
        $browser = 'curl';
    } else if (stripos($ua, 'PostmanRuntime') !== false) {
        $browser = 'Postman';
    }
    // 系统判断
    if (stripos($ua, 'Windows') !== false) {
        $os = 'Windows';
    } else if (stripos($ua, 'iPhone') !== false || stripos($ua, 'iPad') !== false) {
        $os = 'iOS';
    } else if (stripos($ua, 'Android') !== false) {
        $os = 'Android';
    } else if (stripos($ua, 'Macintosh') !== false || stripos($ua, 'Mac OS X') !== false) {
        $os = 'macOS';
    } else if (stripos($ua, 'Linux') !== false) {
        $os = 'Linux';
    }
    // 设备判断
    if (stripos($ua, 'iPad') !== false) {
        $equipment = '平板';
    } else if (stripos($ua, 'iPhone') !== false) {
        $equipment = '手机';
    } else if (stripos($ua, 'Android') !== false && stripos($ua, 'Mobile') !== false) {
        $equipment = '手机';
    } else if (stripos($ua, 'Android') !== false) {
        $equipment = '平板';
    }
    return ['os' => $os, 'browser' => $browser, 'equipment' => $equipment];
}

/**
 * 检查当前用户节点权限
 * @param string $node 节点，比如：system.user/index或者当前控制器下的方法index
 * @return bool
 */
function check_auth($node)
{
    // API 使用明确的权限节点，不依赖已退役的后台 URL 生成规则。
    return \app\common\service\RoleService::auth($node) === true;
}
/**
 * 构建店铺分类树（启用分类，仅两级：顶级 -> 子级，店铺侧栏/筛选用）
 * @param array $rows 已排序的分类行（id,pid,name,icon,sort）
 * @return array
 */
function build_shop_tree(array $rows)
{
    $tree = [];
    $children = [];
    foreach ($rows as $row) {
        if (intval($row['pid']) === 0) {
            $row['children'] = [];
            $tree[intval($row['id'])] = $row;
        } else {
            $children[intval($row['pid'])][] = $row;
        }
    }
    foreach ($tree as $id => &$node) {
        $node['children'] = array_values($children[$id] ?? []);
    }
    return array_values($tree);
}
