<?php

namespace app\common\support;

use HTMLPurifier;
use HTMLPurifier_Config;

/**
 * 富文本入库/出站净化器（白名单净化，核心为官方维护的 HTMLPurifier）
 * - 商品描述、店铺公告、客服回复、群发消息四个富文本字段统一在写入侧清洗，
 *   输出侧（API 回显、存量数据）再清洗一次兜底，因此存量未净化的旧数据无需迁移即安全
 * - 白名单只保留编辑器常用标签（标题/段落/加粗/列表/链接/图片/表格/高亮）与常见排版样式，
 *   script、style、事件属性、javascript:/data: 等危险内容由 HTMLPurifier 按配置剔除
 * - 纯文本输入（不含任何标签形态，含“价格 <100 元”这类只带尖括号的文字）先转义成安全文字
 *   再把换行转成 <br> 输出为安全 HTML：商城 v-html 与后台编辑器都按 HTML 渲染，裸换行会被折叠
 * - 客服回复/群发的写入来源另由应用内标记区分（markHtml/isHtml），会员输入永远按纯文本处理
 * - textOf()/summary() 用于从净化 HTML 派生纯文本字段（content 派生值、工单摘要），
 *   派生而非猜测：只有写入侧明确以 HTML 格式落库的内容才提供富文本回显
 */
class HtmlSanitizer
{
    /**
     * 标签与属性白名单（HTMLPurifier HTML.Allowed 语法：属性以竖线分隔）
     * 刻意不放 form/input/iframe/object/embed 等可交互或可嵌套文档的标签
     * @var string
     */
    // p/h1~h6 允许 style：编辑器“对齐”作用于段落与标题，需保留 text-align（仍受 ALLOWED_CSS 白名单约束）
    // mark 不在 HTMLPurifier 内置 XHTML 定义里，另在 purifier() 中通过原始定义注册后允许 style（高亮底色）
    // a 允许 target/rel：外链在新窗口打开且带 noopener，具体取值由 Attr.AllowedFrameTargets/AllowedRel 限制
    const ALLOWED_TAGS = "p[style],br,strong,b,em,i,u,s,del,mark[style],"
        . "h1[style],h2[style],h3[style],h4[style],h5[style],h6[style],ul,ol,li,"
        . "blockquote,pre,code,hr,div,"
        . "span[style|title],a[href|title|target|rel],img[src|alt|title|width|height],"
        . "table,thead,tbody,tfoot,tr,"
        . "th[align|colspan|rowspan|scope|title],td[align|colspan|rowspan|title]";

    /**
     * style 属性允许的 CSS 声明白名单（不含 url()/expression() 形态的声明，HTMLPurifier 亦兜底剥离）
     * @var string
     */
    const ALLOWED_CSS = "color,background-color,text-align,text-indent,font-weight,"
        . "font-style,text-decoration,text-transform,vertical-align,width,height,border,border-color";

    /**
     * 净化结果字节上限：TEXT 字段 64KB，留足余量；超限输出先按字符截断再重新净化，
     * 避免把半个标签写进库（截断可能破坏标签边界，重净化保证输出仍是完整白名单 HTML）
     * @var int
     */
    const MAX_BYTES = 60000;

    /**
     * 富文本内容的应用内前缀（STX 控制字符）：客服富文本回复、群发富文本入库时加在净化 HTML 前，
     * 读取侧只认这个标记，不根据“内容里有没有尖括号”猜测格式——
     * 存量纯文本（包括旧客服回复、旧群发里出现的“价格 <100 元”）永远按纯文本原样显示；
     * 会员内容从不加前缀，因此也永远不会被当成富文本渲染
     * @var string
     */
    const HTML_PREFIX = "\x02";


    /**
     * 净化富文本 HTML（纯文本输入转成安全 HTML 并保留换行）
     * @param string $html 待清洗内容（编辑器输出或存量数据）
     * @return string 白名单内的安全 HTML；无可见内容返回空串
     */
    public static function clean(string $html): string
    {
        // 入参可能来自已带标记的存储内容（如再次编辑）：先剥掉应用内前缀再净化
        if (strncmp($html, self::HTML_PREFIX, strlen(self::HTML_PREFIX)) === 0) {
            $html = substr($html, strlen(self::HTML_PREFIX));
        }
        $html = trim($html);
        if ($html === "") {
            return "";
        }
        if (preg_match('/<[a-z!\/]/i', $html) !== 1) {
            // 不含任何标签形态即存量纯文本（含“价格 <100 元”这类只带尖括号的文字）：
            // 先转义文字里的 & < >，再把换行转成 <br> 后净化。
            // 调用方（商城 v-html / 后台 Tiptap）按 HTML 渲染，裸换行会被折叠；
            // 输出为安全 HTML 才能让旧描述、旧公告、旧群发的换行真正保留下来。
            $html = nl2br(htmlspecialchars($html, ENT_QUOTES | ENT_HTML401, "UTF-8"), false);
        }
        $out = self::normalizeProtocolRelative(self::purifier()->purify($html));
        $out = trim($out);
        // 可见性判定先解码实体并按 Unicode 空白折叠：&nbsp;/&#160; 这类不可见空白不能算有内容
        // （trim 只裁 ASCII 空白，U+00A0 需正则 /u 折叠，故不用 trim 判定）
        // 图片、分隔线等非文字节点即使没有文本也是有效内容，先排除再判空
        $hasNode = preg_match('/<(?:img|hr|table)\b/i', $out) === 1;
        if ($out === "" || (!$hasNode && preg_replace('/\s+/u', '', html_entity_decode(strip_tags($out), ENT_QUOTES | ENT_HTML401, "UTF-8")) === '')) {
            // 清洗后只剩 <p><br></p> 之类的不可见内容，按"无内容"处理，
            // 避免空白段落被当成有效富文本入库
            return "";
        }
        if (strlen($out) > self::MAX_BYTES) {
            $out = self::normalizeProtocolRelative(self::purifier()->purify(mb_substr($out, 0, 15000)));
            $out = trim($out);
        }
        return $out;
    }

    /**
     * 给净化后的富文本加应用内标记（只有后台明确以 html 格式提交的内容才调用）
     * @param string $html 已净化 HTML
     * @return string 带标记的内容
     */
    public static function markHtml(string $html): string
    {
        return self::HTML_PREFIX . $html;
    }

    /**
     * 判断存储内容是否为本应用写入的富文本（仅认前缀标记，不猜测内容）
     * @param string $stored 库中原始内容
     * @return bool
     */
    public static function isHtml(string $stored): bool
    {
        return strncmp((string)$stored, self::HTML_PREFIX, strlen(self::HTML_PREFIX)) === 0;
    }

    /**
     * 取出带标记内容里的 HTML（未带标记时返回空串，调用方据此回退纯文本）
     * @param string $stored 库中原始内容
     * @return string 净化 HTML 或空串
     */
    public static function htmlOf(string $stored): string
    {
        // 出站再净化一次兜底：带标记只证明写入来源是富文本，不等于内容一定符合当前白名单
        return self::isHtml($stored) ? self::clean(substr((string)$stored, strlen(self::HTML_PREFIX))) : '';
    }

    /**
     * 由净化 HTML 派生纯文本（标签剥离、实体解码）
     * 只用于已确认是富文本的内容（客服富文本回复、群发富文本）；纯文本请直接用原值
     * @param string $html 净化后的 HTML
     * @return string 纯文本
     */
    public static function textOf(string $html): string
    {
        $text = trim(strip_tags((string)$html));
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML401, "UTF-8");
        return trim($text);
    }

    /**
     * 生成不带标签的文本摘要（工单 last_content 用）
     * 按来源区分：富文本剥标签派生，纯文本只折叠空白——不能对纯文本调用 strip_tags
     * 按字符截断，摘要字段 varchar(255) 安全
     * @param string $content 净化后的 HTML 或纯文本
     * @param bool $isHtml 内容是否为富文本（调用方按写入来源确定，不做猜测）
     * @param int $limit 最大字符数
     * @return string 摘要文本
     */
    public static function summary(string $content, bool $isHtml = false, int $limit = 255): string
    {
        $text = $isHtml ? self::textOf($content) : $content;
        $text = trim(preg_replace("/\s+/u", " ", $text) ?? $text);
        if (mb_strlen($text) > $limit) {
            $text = mb_substr($text, 0, $limit);
        }
        return trim($text);
    }

    /**
     * 协议相对地址补全协议（//evil.com 跟随发起页协议，仍是跨站跳转，
     * 不属于站内相对路径；统一补 https: 成为明确的 http(s) 链接，
     * 而非留一个"协议空档"让浏览器按页面协议解析）
     * @param string $html 已净化 HTML
     * @return string 处理后的 HTML
     */
    private static function normalizeProtocolRelative(string $html): string
    {
        return preg_replace_callback(
            "#(href|src)=\"(//[^\"\\s]+)\"#i",
            static fn (array $m) => $m[1] . "=\"https:" . $m[2] . "\"",
            $html
        ) ?? $html;
    }

    /**
     * HTMLPurifier 单例（实例化开销大，模块级复用；配置只构建一次）
     * @return HTMLPurifier
     */
    private static function purifier(): HTMLPurifier
    {
        static $purifier = null;
        if ($purifier === null) {
            $config = HTMLPurifier_Config::createDefault();
            $config->set("HTML.Doctype", "XHTML 1.0 Transitional");
            $config->set("HTML.Allowed", self::ALLOWED_TAGS);
            $config->set("CSS.AllowedProperties", self::ALLOWED_CSS);
            // 只放行 http/https 与站内相对路径；mailto:、data:、javascript: 等一律拒绝，
            // 图片必须走后台上传接口拿站内地址，不接受内联 base64
            $config->set("URI.AllowedSchemes", ["http" => true, "https" => true, "relative" => true]);
            // 外链只允许新窗口打开并携带安全 rel，防止 tabnabbing 与任意外部 target 值
            $config->set("Attr.AllowedFrameTargets", ["_blank"]);
            $config->set("Attr.AllowedRel", ["noopener", "noreferrer", "nofollow"]);
            // mark 不在 HTMLPurifier 的 XHTML 定义里，通过原始定义注册后才允许 style（高亮底色）；
            // 必须在设置 HTML.Allowed 之后调用 getHTMLDefinition(true)，否则配置已冻结抛错
            $definition = $config->getHTMLDefinition(true);
            if ($definition !== null) {
                $definition->addElement("mark", "Inline", "Inline", "Common", ["style" => "Text"]);
            }
            // 其余安全项（事件属性、script、危险协议、CSS 表达式）保持 HTMLPurifier 默认拒绝
            $purifier = new HTMLPurifier($config);
        }
        return $purifier;
    }
}
