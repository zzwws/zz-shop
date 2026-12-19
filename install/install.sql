-- phpMyAdmin SQL Dump
-- version 5.1.3
-- https://www.phpmyadmin.net/
--
-- 主机： localhost
-- 生成日期： 2025-02-28 16:42:48
-- 服务器版本： 5.7.40
-- PHP 版本： 7.4.33

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;

-- 会员登录会话：凭据只保存 SHA-256 摘要。
CREATE TABLE IF NOT EXISTS `zz_shop_user_session` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int unsigned NOT NULL,
  `token_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `user_agent` varchar(255) NOT NULL DEFAULT '',
  `ip` varchar(64) NOT NULL DEFAULT '',
  `created_at` bigint NOT NULL,
  `last_seen_at` bigint NOT NULL,
  `idle_expires_at` bigint NOT NULL,
  `absolute_expires_at` bigint NOT NULL,
  `revoked_at` bigint NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`), UNIQUE KEY `uk_token_hash` (`token_hash`),
  KEY `idx_user_active` (`user_id`,`revoked_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='会员登录会话';

-- 新后台个人通知：每位管理员独立已读状态。
CREATE TABLE IF NOT EXISTS `zz_system_notification` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL COMMENT '收件人管理员ID',
  `type` varchar(32) NOT NULL COMMENT '业务类型',
  `title` varchar(150) NOT NULL COMMENT '标题',
  `content` text NOT NULL COMMENT '内容',
  `url` varchar(2048) NOT NULL DEFAULT '' COMMENT '通知链接',
  `is_read` tinyint(1) NOT NULL DEFAULT 0 COMMENT '是否已读',
  `create_time` bigint NOT NULL COMMENT '创建时间（秒）',
  PRIMARY KEY (`id`),
  KEY `idx_user_id_id` (`user_id`, `id`),
  KEY `idx_user_id_read` (`user_id`, `is_read`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='用户通知收件箱';
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- 数据库： `zz_cn`
--

-- --------------------------------------------------------

--
-- 表的结构 `zz_system_user`
--

CREATE TABLE `zz_system_user` (
  `id` int(11) NOT NULL COMMENT 'ID',
  `username` varchar(20) COLLATE utf8_unicode_ci NOT NULL COMMENT '用户名',
  `pid` int(11) NOT NULL COMMENT '上级账号ID，0为顶级',
  `nickname` varchar(30) COLLATE utf8_unicode_ci NOT NULL DEFAULT '' COMMENT '用户昵称',
  `password` varchar(70) COLLATE utf8_unicode_ci NOT NULL COMMENT '用户密码',
  `status` int(1) NOT NULL COMMENT '用户状态：0禁用，1开启',
  `create_time` bigint(20) NOT NULL COMMENT '创建时间',
  `update_time` bigint(20) NOT NULL COMMENT '更新时间',
  `login_time` bigint(20) NOT NULL COMMENT '登录时间',
  `phone` varchar(20) COLLATE utf8_unicode_ci NOT NULL COMMENT '手机号',
  `email` varchar(30) COLLATE utf8_unicode_ci NOT NULL COMMENT '邮箱',
  `role` int(11) NOT NULL COMMENT '角色',
  `dept` int(11) NOT NULL COMMENT '部门（角色为0时按部门权限）',
  `post` int(11) NOT NULL COMMENT '岗位（选部门后可选，按部门权限减岗位排除节点）',
  `data_scope` tinyint(1) NOT NULL COMMENT '数据权限：1当前用户，2当前组员，3当前部门',
  `head_img` varchar(120) COLLATE utf8_unicode_ci NOT NULL COMMENT '用户头像',
  `remarks` varchar(20) COLLATE utf8_unicode_ci NOT NULL COMMENT '备注'
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci COMMENT='用户管理';

--
-- 转存表中的数据 `zz_system_user`
--

INSERT INTO `zz_system_user` (`id`, `username`, `nickname`, `password`, `status`, `create_time`, `update_time`, `login_time`, `phone`, `email`, `role`, `dept`, `post`, `data_scope`, `head_img`, `remarks`) VALUES
(1, 'admin', 'admin', '$2y$10$1boQ2ax65pD7F8BKBzQdD.2h.WbP/Iz3a9wWBCZMjXYuh/tAlirt6', 1, 1740537601, 1740726698, 1740726698, '', '', 1, 0, 0, 2, '/static/admin/images/head.jpg', '');

-- --------------------------------------------------------

--
-- 表的结构 `zz_system_config`
--

CREATE TABLE `zz_system_config` (
  `k` varchar(30) COLLATE utf8_unicode_ci NOT NULL,
  `v` text COLLATE utf8_unicode_ci NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci COMMENT='配置管理';

--
-- 转存表中的数据 `zz_system_config`
--

INSERT INTO `zz_system_config` (`k`, `v`) VALUES
('ali_AccessKeyId', ''),
('ali_Secret', ''),
('ali_sign', ''),
('alioss_access_key_id', ''),
('alioss_access_key_se', ''),
('alioss_access_key_secret', ''),
('alioss_bucket', ''),
('alioss_domain', ''),
('alioss_endpoint', ''),
('cdn_alioss_access_key', ''),
('cdn_alioss_secret_key', ''),
('cdn_qnoss_access_key', ''),
('cdn_qnoss_secret_key', ''),
('cdn_txcos_access_key', ''),
('cdn_txcos_secret_key', ''),
('cdn_type', '0'),
('description', 'ZzAdmin'),
('e_char_set', 'utf-8'),
('e_from_name', '至尊网络'),
('e_host', 'smtp.163.com'),
('e_password', '123456'),
('e_port', '465'),
('e_set_from', 'zhizun_web@163.com'),
('e_smtp_secure', 'ssl'),
('e_status', '0'),
('e_username', 'zhizun_web@163.com'),
('email', ''),
('footer', 'Copyright © <script>document.write((new Date).getFullYear());</script> <a href=\"http://www.zzwws.cn\"  target=\"_blank\">ZzAdmin</a> All Rights Reserved'),
('ip_region_api', 'http://ip-api.com/json/{ip}?lang=zh-CN&fields=status,country,regionName,city,isp'),
('ip_region_field', 'country,regionName,city|isp'),
('keywords', 'ZzAdmin'),
('logo_title', 'ZzAdmin'),
('logo_image', '/static/admin/images/logo.png'),
('favicon', '/favicon.ico'),
('phone', ''),
('qnoss_access_key', ''),
('qnoss_bucket', ''),
('qnoss_domain', ''),
('qnoss_secret_key', ''),
('qq', '2352164397'),
('sms_status', '0'),
('tecos_bucket', ''),
('title', 'ZzAdmin'),
('txcos_domain', ''),
('txcos_region', ''),
('txcos_secret_id', ''),
('txcos_secret_key', ''),
('upload_allow_ext', 'doc,gif,ico,icon,jpg,mp3,mp4,p12,pem,png,rar,jpeg'),
('upload_allow_size', '5'),
('upload_type', '0'),
('url', 'http://www.zzwws.cn/'),
('weixin', ''),
('alioss_save_path', ''),
('txcos_save_path', ''),
('qnoss_save_path', '');

-- --------------------------------------------------------

--
-- 表的结构 `zz_system_log`
--

CREATE TABLE `zz_system_log` (
  `id` int(11) NOT NULL COMMENT 'ID',
  `uid` int(11) NOT NULL COMMENT '用户id：0系统，-1游客',
  `content` text COLLATE utf8_unicode_ci NOT NULL COMMENT '内容',
  `title` varchar(100) COLLATE utf8_unicode_ci NOT NULL DEFAULT '' COMMENT '请求标题',
  `ip` bigint(20) NOT NULL COMMENT 'ip地址',
  `ip_v6` varchar(45) COLLATE utf8_unicode_ci NOT NULL DEFAULT '' COMMENT 'ipv6地址',
  `region` varchar(50) COLLATE utf8_unicode_ci NOT NULL DEFAULT '' COMMENT '地区',
  `isp` varchar(50) COLLATE utf8_unicode_ci NOT NULL DEFAULT '' COMMENT '运营商',
  `os` varchar(50) COLLATE utf8_unicode_ci NOT NULL DEFAULT '' COMMENT '系统',
  `browser` varchar(50) COLLATE utf8_unicode_ci NOT NULL DEFAULT '' COMMENT '浏览器',
  `equipment` varchar(10) COLLATE utf8_unicode_ci NOT NULL DEFAULT '' COMMENT '设备：PC/手机/平板',
  `route_type` varchar(10) COLLATE utf8_unicode_ci NOT NULL DEFAULT '' COMMENT '路由类型：GET/POST',
  `route_url` varchar(255) COLLATE utf8_unicode_ci NOT NULL DEFAULT '' COMMENT '路由地址',
  `request_data` text COLLATE utf8_unicode_ci COMMENT '请求数据JSON',
  `callback_data` text COLLATE utf8_unicode_ci COMMENT '回调数据JSON',
  `create_time` bigint(20) NOT NULL COMMENT '创建时间',
  `update_time` bigint(20) NOT NULL COMMENT '更新时间'
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci COMMENT='日志管理';

-- --------------------------------------------------------

--
-- 表的结构 `zz_system_menu`
--

CREATE TABLE `zz_system_menu` (
  `id` int(11) UNSIGNED NOT NULL COMMENT 'ID',
  `pid` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '父ID',
  `title` varchar(20) NOT NULL DEFAULT '' COMMENT '名称',
  `icon` varchar(30) NOT NULL DEFAULT '' COMMENT '菜单图标',
  `href` varchar(100) NOT NULL DEFAULT '' COMMENT '链接',
  `target` varchar(10) NOT NULL DEFAULT '_self' COMMENT '链接打开方式',
  `sort` int(11) DEFAULT '0' COMMENT '菜单排序',
  `status` tinyint(1) UNSIGNED NOT NULL DEFAULT '1' COMMENT '状态(0:禁用,1:启用)',
  `remark` varchar(50) DEFAULT NULL COMMENT '备注信息',
  `create_time` bigint(20) NOT NULL COMMENT '创建时间',
  `update_time` bigint(20) NOT NULL COMMENT '更新时间'
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COMMENT='系统菜单表' ROW_FORMAT=COMPACT;

--
-- 转存表中的数据 `zz_system_menu`
--

INSERT INTO `zz_system_menu` (`id`, `pid`, `title`, `icon`, `href`, `target`, `sort`, `status`, `remark`, `create_time`, `update_time`) VALUES
(250, 0, '系统管理', 'fa fa-cog', '', '_self', 0, 1, '', 0, 0),
(251, 250, '用户管理', 'fa fa-user', 'system.user/index', '_self', 1, 1, '', 0, 0),
(253, 250, '节点管理', 'fa fa-circle', 'system.node/index', '_self', 6, 1, '', 0, 0),
(254, 250, '配置管理', 'fa fa-asterisk', 'system.config/edit', '_self', 7, 1, '', 0, 0),
(255, 250, '菜单管理', 'fa fa-tree', 'system.menu/index', '_self', 5, 1, '', 0, 0),
(260, 250, '快捷入口', 'fa fa-arrow-circle-right', 'system.quick/index', '_self', 10, 1, '', 0, 0),
(261, 250, '角色管理', 'fa fa-bitbucket-square', 'system.role/index', '_self', 2, 1, '', 0, 0),
(262, 250, '日志管理', 'fa fa-cogs', 'system.log/index', '_self', 8, 1, '', 1676683415, 1676683415),
(263, 250, '系统公告', 'fa fa-bell', 'system.notice/index', '_self', 9, 1, '', 1676861385, 1676861385),
(264, 250, 'IP白名单', 'fa fa-shield', 'system.ip/index', '_self', 11, 1, '', 1755880800, 1755880800),
(265, 250, '上传管理', 'fa fa-cloud-upload', 'system.upload/index', '_self', 12, 1, '', 1755880800, 1755880800),
(266, 250, '图标列表', 'fa fa-th-large', 'system.icon/index', '_self', 13, 1, '', 1755960000, 1755960000),
(267, 250, '部门管理', 'fa fa-sitemap', 'system.dept/index', '_self', 3, 1, '', 1755960000, 1755960000),
(268, 250, '岗位管理', 'fa fa-id-badge', 'system.post/index', '_self', 4, 1, '', 1755960000, 1755960000);

-- --------------------------------------------------------

--
-- 表的结构 `zz_system_node`
--

CREATE TABLE `zz_system_node` (
  `id` int(11) UNSIGNED NOT NULL COMMENT 'ID',
  `node` varchar(100) DEFAULT NULL COMMENT '节点代码',
  `title` varchar(20) DEFAULT NULL COMMENT '节点标题',
  `type` tinyint(1) DEFAULT '3' COMMENT '节点类型（1：控制器，2：节点）',
  `is_auth` tinyint(1) UNSIGNED DEFAULT '1' COMMENT '是否启动RBAC权限控制',
  `create_time` bigint(20) DEFAULT NULL COMMENT '创建时间',
  `update_time` bigint(20) NOT NULL COMMENT '更新时间'
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COMMENT='系统节点表' ROW_FORMAT=COMPACT;

--
-- 转存表中的数据 `zz_system_node`
--

INSERT INTO `zz_system_node` (`id`, `node`, `title`, `type`, `is_auth`, `create_time`, `update_time`) VALUES
(1, 'system.user', '用户管理', 1, 1, 1667899551, 0),
(2, 'system.user/index', '列表', 2, 1, 1667899551, 0),
(3, 'system.user/add', '添加', 2, 1, 1667899551, 0),
(5, 'system.user/edit', '编辑', 2, 1, 1667899551, 0),
(6, 'system.user/status', '状态', 2, 1, 1667899551, 0),
(7, 'system.user/del', '删除', 2, 1, 1667899551, 0),
(8, 'system.user/info', '基本资料', 2, 1, 1667899551, 0),
(9, 'system.config', '配置管理', 1, 1, 1667899551, 0),
(11, 'system.menu', '菜单管理', 1, 1, 1667899551, 0),
(12, 'system.menu/index', '列表', 2, 1, 1667899551, 0),
(13, 'system.menu/status', '状态', 2, 1, 1667899551, 0),
(14, 'system.menu/sort', '排序', 2, 1, 1667899551, 0),
(15, 'system.menu/add', '添加', 2, 1, 1667899551, 0),
(17, 'system.menu/addSub', '添加下级', 2, 1, 1667899551, 0),
(18, 'system.menu/edit', '修改', 2, 1, 1667899551, 0),
(19, 'system.menu/del', '删除', 2, 1, 1667899551, 0),
(20, 'system.node', '节点管理', 1, 1, 1667899551, 0),
(21, 'system.node/index', '列表', 2, 1, 1667899551, 0),
(22, 'system.node/status', '状态', 2, 1, 1667899551, 0),
(23, 'system.node/refreshNode', '节点更新', 2, 1, 1667899551, 0),
(24, 'system.node/clearNode', '清除失效节点', 2, 1, 1667899551, 0),
(25, 'system.quick', '快捷入口', 1, 1, 1667899551, 0),
(26, 'system.quick/index', '列表', 2, 1, 1667899551, 0),
(27, 'system.quick/status', '状态', 2, 1, 1667899551, 0),
(28, 'system.quick/sort', '排序', 2, 1, 1667899551, 0),
(29, 'system.quick/add', '添加', 2, 1, 1667899551, 0),
(32, 'system.quick/edit', '修改', 2, 1, 1667899551, 0),
(33, 'system.quick/del', '删除', 2, 1, 1667899551, 0),
(49, 'system.role', '角色管理', 1, 1, 1676273504, 0),
(50, 'system.role/index', '列表', 2, 1, 1676273504, 0),
(51, 'system.role/add', '添加', 2, 1, 1676273504, 0),
(53, 'system.role/edit', '编辑', 2, 1, 1676273504, 0),
(54, 'system.role/status', '状态', 2, 1, 1676273504, 0),
(55, 'system.role/del', '删除', 2, 1, 1676273504, 0),
(69, 'system.log', '日志管理', 1, 1, 1676682705, 1676682705),
(70, 'system.log/index', '列表', 2, 1, 1676682705, 1676682705),
(73, 'system.log/del', '删除', 2, 1, 1676682705, 1676682705),
(75, 'system.notice', '系统公告', 1, 1, 1676860823, 1676860823),
(76, 'system.notice/index', '列表', 2, 1, 1676860823, 1676860823),
(77, 'system.notice/add', '添加', 2, 1, 1676860823, 1676860823),
(78, 'system.notice/edit', '编辑', 2, 1, 1676860823, 1676860823),
(79, 'system.notice/del', '删除', 2, 1, 1676860823, 1676860823),
(80, 'system.notice/status', '状态', 2, 1, 1676860823, 1676860823),
(87, 'system.user/password', '修改密码', 2, 1, 1676973314, 1676973314),
(88, 'system.config/edit', '编辑', 2, 1, 1677033743, 1677033743),
(89, 'system.notice/sort', '排序', 2, 1, 1740541638, 1740541638),
(90, 'system.download', '下载中心', 1, 1, 1747278952, 1747278952),
(91, 'system.download/index', '列表', 2, 1, 1747278952, 1747278952),
(92, 'system.ip', 'IP白名单', 1, 1, 1755880800, 1755880800),
(93, 'system.ip/index', '列表', 2, 1, 1755880800, 1755880800),
(94, 'system.ip/add', '添加', 2, 1, 1755880800, 1755880800),
(95, 'system.ip/edit', '编辑', 2, 1, 1755880800, 1755880800),
(96, 'system.ip/del', '删除', 2, 1, 1755880800, 1755880800),
(97, 'system.ip/status', '状态', 2, 1, 1755880800, 1755880800),
(98, 'system.upload', '上传管理', 1, 1, 1755880800, 1755880800),
(99, 'system.upload/index', '列表', 2, 1, 1755880800, 1755880800),
(100, 'system.upload/del', '删除', 2, 1, 1755880800, 1755880800),
(101, 'system.upload/files', '素材库', 2, 1, 1755880800, 1755880800),
(102, 'system.log/detail', '详情', 2, 1, 1755880800, 1755880800),
(103, 'system.icon', '图标列表', 1, 1, 1755960000, 1755960000),
(104, 'system.icon/index', '列表', 2, 1, 1755960000, 1755960000),
(105, 'index/upload', '文件上传', 2, 1, 1755960000, 1755960000),
(106, 'index/checkUpdate', '检查更新', 2, 1, 1755960000, 1755960000),
(107, 'index/update', '在线更新', 2, 1, 1755960000, 1755960000),
(108, 'index/clear', '清空缓存', 2, 1, 1755960000, 1755960000);

-- --------------------------------------------------------

--
-- 表的结构 `zz_system_notice`
--

CREATE TABLE `zz_system_notice` (
  `id` int(11) NOT NULL COMMENT 'ID',
  `title` varchar(50) COLLATE utf8_unicode_ci NOT NULL COMMENT '标题',
  `content` text COLLATE utf8_unicode_ci NOT NULL COMMENT '内容',
  `status` int(1) NOT NULL COMMENT '状态：0关闭，1开启',
  `sort` int(2) NOT NULL COMMENT '排序',
  `create_time` bigint(20) NOT NULL COMMENT '创建时间',
  `update_time` bigint(20) NOT NULL COMMENT '更新时间'
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci COMMENT='系统公告';

-- --------------------------------------------------------

--
-- 表的结构 `zz_system_quick`
--

CREATE TABLE `zz_system_quick` (
  `id` int(11) NOT NULL COMMENT 'ID',
  `sort` int(11) NOT NULL COMMENT '排序',
  `title` varchar(20) COLLATE utf8_unicode_ci NOT NULL COMMENT '权限名称',
  `icon` varchar(30) COLLATE utf8_unicode_ci NOT NULL COMMENT '图标',
  `href` varchar(100) COLLATE utf8_unicode_ci NOT NULL COMMENT '快捷链接',
  `remark` varchar(100) COLLATE utf8_unicode_ci NOT NULL COMMENT '备注',
  `status` int(1) NOT NULL COMMENT '状态：0关闭，1开启',
  `create_time` bigint(20) NOT NULL COMMENT '创建时间',
  `update_time` bigint(20) NOT NULL COMMENT '更新时间'
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci COMMENT='快捷入口';

--
-- 转存表中的数据 `zz_system_quick`
--

INSERT INTO `zz_system_quick` (`id`, `sort`, `title`, `icon`, `href`, `remark`, `status`, `create_time`, `update_time`) VALUES
(1, 0, '用户管理', 'fa fa-user', 'system.user/index', '', 1, 1676622894, 1676622894),
(2, 1, '角色管理', 'fa fa-bitbucket', 'system.role/index', '', 1, 1676880931, 1676880931),
(3, 2, '菜单管理', 'fa fa-tree', 'system.menu/index', '', 1, 1676881682, 1676881682),
(4, 3, '节点管理', 'fa fa-list', 'system.node/index', '', 1, 1676881718, 1676881718),
(5, 4, '配置管理', 'fa fa-asterisk', 'system.config/index', '', 1, 1676881751, 1676881751);

-- --------------------------------------------------------

--
-- 表的结构 `zz_system_role`
--

CREATE TABLE `zz_system_role` (
  `id` int(11) NOT NULL COMMENT 'ID',
  `name` varchar(20) COLLATE utf8_unicode_ci NOT NULL COMMENT '角色名',
  `auth` text COLLATE utf8_unicode_ci NOT NULL COMMENT '权限',
  `status` int(1) NOT NULL COMMENT '状态：0禁用，1开启',
  `create_time` bigint(20) NOT NULL COMMENT '创建时间',
  `update_time` bigint(20) NOT NULL COMMENT '更新时间'
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci COMMENT='角色管理';

--
-- 转存表中的数据 `zz_system_role`
--

INSERT INTO `zz_system_role` (`id`, `name`, `auth`, `status`, `create_time`, `update_time`) VALUES
(1, '管理员', '1,2,3,5,6,7,8,87,9,88,11,12,13,14,15,17,18,19,20,21,22,23,24,25,26,27,28,29,32,33,49,50,51,53,54,55,69,70,73,75,76,77,78,79,80,89,90,91,92,93,94,95,96,97,98,99,100,101,102,103,104,105,106,107,108', 1, 1676430741, 1676430741);

-- --------------------------------------------------------

--
-- 表的结构 `zz_system_dept`
--

CREATE TABLE `zz_system_dept` (
  `id` int(11) NOT NULL COMMENT 'ID',
  `pid` int(11) NOT NULL DEFAULT '0' COMMENT '上级部门ID，0为顶级',
  `name` varchar(30) COLLATE utf8_unicode_ci NOT NULL COMMENT '部门名称',
  `auth` text COLLATE utf8_unicode_ci COMMENT '权限节点（逗号分隔节点ID，同角色auth）',
  `sort` int(11) NOT NULL DEFAULT '0' COMMENT '排序',
  `status` int(1) NOT NULL DEFAULT '1' COMMENT '状态：0禁用，1开启',
  `remarks` varchar(20) COLLATE utf8_unicode_ci NOT NULL DEFAULT '' COMMENT '备注',
  `create_time` bigint(20) NOT NULL COMMENT '创建时间',
  `update_time` bigint(20) NOT NULL COMMENT '更新时间'
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci COMMENT='部门管理';

-- --------------------------------------------------------

--
-- 表的结构 `zz_system_post`
--

CREATE TABLE `zz_system_post` (
  `id` int(11) NOT NULL COMMENT 'ID',
  `dept_id` int(11) NOT NULL DEFAULT '0' COMMENT '所属部门ID',
  `name` varchar(30) COLLATE utf8_unicode_ci NOT NULL COMMENT '岗位名称',
  `auth` text COLLATE utf8_unicode_ci COMMENT '分配的权限节点（逗号分隔节点ID，勾选授权，范围为部门授权节点）',
  `sort` int(11) NOT NULL DEFAULT '0' COMMENT '排序',
  `status` int(1) NOT NULL DEFAULT '1' COMMENT '状态：0禁用，1开启',
  `remarks` varchar(20) COLLATE utf8_unicode_ci NOT NULL DEFAULT '' COMMENT '备注',
  `create_time` bigint(20) NOT NULL COMMENT '创建时间',
  `update_time` bigint(20) NOT NULL COMMENT '更新时间'
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci COMMENT='岗位管理';

-- --------------------------------------------------------

--
-- 表的结构 `zz_system_download`
--

CREATE TABLE `zz_system_download` (
  `id` int(11) NOT NULL COMMENT 'ID',
  `uid` int(11) NOT NULL COMMENT '用户ID',
  `title` varchar(100) NOT NULL COMMENT '下载内容',
  `status` int(1) NOT NULL COMMENT '状态',
  `url` varchar(120) NOT NULL COMMENT '下载地址',
  `msg` varchar(20) NOT NULL COMMENT '错误信息',
  `create_time` bigint(20) NOT NULL COMMENT '创建时间',
  `update_time` bigint(20) NOT NULL COMMENT '更新时间'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='下载中心';

-- --------------------------------------------------------

--
-- 表的结构 `zz_system_ip`
--

CREATE TABLE `zz_system_ip` (
  `id` int(11) NOT NULL COMMENT 'ID',
  `ip` varchar(50) NOT NULL DEFAULT '' COMMENT 'IP地址（支持单IP/通配符/CIDR）',
  `status` int(1) NOT NULL DEFAULT '1' COMMENT '状态：0禁用，1开启',
  `remarks` varchar(100) NOT NULL DEFAULT '' COMMENT '备注',
  `create_time` bigint(20) NOT NULL COMMENT '创建时间',
  `update_time` bigint(20) NOT NULL COMMENT '更新时间'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='IP白名单';

-- --------------------------------------------------------

--
-- 表的结构 `zz_system_upload`
--

CREATE TABLE `zz_system_upload` (
  `id` int(11) NOT NULL COMMENT 'ID',
  `uid` int(11) NOT NULL DEFAULT '0' COMMENT '上传用户ID：0系统',
  `upload_type` int(1) NOT NULL DEFAULT '0' COMMENT '存储位置：0本地，1七牛云，2腾讯云，3阿里云',
  `image_info` varchar(100) NOT NULL DEFAULT '' COMMENT '图片信息（宽x高，大小）',
  `url` varchar(255) NOT NULL DEFAULT '' COMMENT '保存地址',
  `original_name` varchar(255) NOT NULL DEFAULT '' COMMENT '文件原名',
  `mime` varchar(50) NOT NULL DEFAULT '' COMMENT 'mime类型',
  `ext` varchar(10) NOT NULL DEFAULT '' COMMENT '文件后缀',
  `status` tinyint(1) NOT NULL DEFAULT '0' COMMENT '使用状态：0未使用，1已使用',
  `create_time` bigint(20) NOT NULL COMMENT '创建时间',
  `update_time` bigint(20) NOT NULL COMMENT '更新时间'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='上传管理';

--
-- 转储表的索引
--

--
-- 表的索引 `zz_system_user`
--
ALTER TABLE `zz_system_user`
  ADD PRIMARY KEY (`id`);

--
-- 表的索引 `zz_system_config`
--
ALTER TABLE `zz_system_config`
  ADD PRIMARY KEY (`k`);

--
-- 表的索引 `zz_system_log`
--
ALTER TABLE `zz_system_log`
  ADD PRIMARY KEY (`id`);

--
-- 表的索引 `zz_system_menu`
--
ALTER TABLE `zz_system_menu`
  ADD PRIMARY KEY (`id`),
  ADD KEY `title` (`title`),
  ADD KEY `href` (`href`);

--
-- 表的索引 `zz_system_node`
--
ALTER TABLE `zz_system_node`
  ADD PRIMARY KEY (`id`),
  ADD KEY `node` (`node`) USING BTREE;

--
-- 表的索引 `zz_system_notice`
--
ALTER TABLE `zz_system_notice`
  ADD PRIMARY KEY (`id`);

--
-- 表的索引 `zz_system_quick`
--
ALTER TABLE `zz_system_quick`
  ADD PRIMARY KEY (`id`);

--
-- 表的索引 `zz_system_role`
--
ALTER TABLE `zz_system_role`
  ADD PRIMARY KEY (`id`);

--
-- 表的索引 `zz_system_dept`
--
ALTER TABLE `zz_system_dept`
  ADD PRIMARY KEY (`id`),
  ADD KEY `pid` (`pid`);

--
-- 表的索引 `zz_system_post`
--
ALTER TABLE `zz_system_post`
  ADD PRIMARY KEY (`id`),
  ADD KEY `dept_id` (`dept_id`);

--
-- 表的索引 `zz_system_download`
--
ALTER TABLE `zz_system_download`
  ADD PRIMARY KEY (`id`);

--
-- 表的索引 `zz_system_ip`
--
ALTER TABLE `zz_system_ip`
  ADD PRIMARY KEY (`id`),
  ADD KEY `status` (`status`);

--
-- 表的索引 `zz_system_upload`
--
ALTER TABLE `zz_system_upload`
  ADD PRIMARY KEY (`id`),
  ADD KEY `uid` (`uid`),
  ADD KEY `mime` (`mime`);

--
-- 在导出的表使用AUTO_INCREMENT
--

--
-- 使用表AUTO_INCREMENT `zz_system_user`
--
ALTER TABLE `zz_system_user`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT COMMENT 'ID', AUTO_INCREMENT=2;

--
-- 使用表AUTO_INCREMENT `zz_system_log`
--
ALTER TABLE `zz_system_log`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT COMMENT 'ID', AUTO_INCREMENT=14;

--
-- 使用表AUTO_INCREMENT `zz_system_menu`
--
ALTER TABLE `zz_system_menu`
  MODIFY `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'ID', AUTO_INCREMENT=286;

--
-- 使用表AUTO_INCREMENT `zz_system_dept`
--
ALTER TABLE `zz_system_dept`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT COMMENT 'ID';

--
-- 使用表AUTO_INCREMENT `zz_system_post`
--
ALTER TABLE `zz_system_post`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT COMMENT 'ID';

--
-- 使用表AUTO_INCREMENT `zz_system_node`
--
ALTER TABLE `zz_system_node`
  MODIFY `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'ID', AUTO_INCREMENT=183;

--
-- 使用表AUTO_INCREMENT `zz_system_notice`
--
ALTER TABLE `zz_system_notice`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT COMMENT 'ID', AUTO_INCREMENT=4;

--
-- 使用表AUTO_INCREMENT `zz_system_quick`
--
ALTER TABLE `zz_system_quick`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT COMMENT 'ID', AUTO_INCREMENT=6;

--
-- 使用表AUTO_INCREMENT `zz_system_role`
--
ALTER TABLE `zz_system_role`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT COMMENT 'ID', AUTO_INCREMENT=2;

--
-- 使用表AUTO_INCREMENT `zz_system_download`
--
ALTER TABLE `zz_system_download`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT COMMENT 'ID', AUTO_INCREMENT=27;

--
-- 使用表AUTO_INCREMENT `zz_system_ip`
--
ALTER TABLE `zz_system_ip`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT COMMENT 'ID', AUTO_INCREMENT=1;

--
-- 使用表AUTO_INCREMENT `zz_system_upload`
--
ALTER TABLE `zz_system_upload`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT COMMENT 'ID', AUTO_INCREMENT=1;
-- ======================================================================
-- 至尊云店铺（发卡系统）新增表与初始数据
-- ======================================================================

-- 1. 商品分类（pid 支持多级）
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `zz_shop_category` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'ID',
  `pid` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '上级分类ID，0为顶级',
  `name` varchar(60) NOT NULL DEFAULT '' COMMENT '分类名称',
  `icon` varchar(255) NOT NULL DEFAULT '' COMMENT '分类图标（通用相对路径）',
  `sort` int(11) NOT NULL DEFAULT '0' COMMENT '排序（越小越靠前）',
  `status` tinyint(1) NOT NULL DEFAULT '1' COMMENT '状态：0停用，1启用',
  `hidden` tinyint(1) UNSIGNED NOT NULL DEFAULT 0 COMMENT '隐藏分类：0公开，1仅直达',
  `create_time` bigint NOT NULL DEFAULT '0' COMMENT '创建时间',
  `update_time` bigint NOT NULL DEFAULT '0' COMMENT '更新时间',
  PRIMARY KEY (`id`),
  KEY `idx_pid_sort` (`pid`,`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='店铺商品分类';

-- ----------------------------------------------------------------------
-- 2. 商品
-- 价格链：会员价/等级独立价 -> 批发档位(满量折价) -> 等级折扣 -> 优惠券 -> 支付手续费
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `zz_shop_commodity` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'ID',
  `category_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '商品分类ID',
  `name` varchar(120) NOT NULL DEFAULT '' COMMENT '商品名称',
  `description` text COMMENT '商品说明（富文本）',
  `purchase_fields` text NULL COMMENT '购买字段定义 JSON',
  `cover` varchar(255) NOT NULL DEFAULT '' COMMENT '商品封面（通用相对路径）',
  `tags` varchar(500) NOT NULL DEFAULT '' COMMENT '商品标签，JSON数组：[{text:热销,color:#ff6b35}]',
  `factory_price` decimal(10,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '成本单价（仅后台统计用，不对外展示）',
  `price` decimal(10,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '游客价',
  `user_price` decimal(10,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '会员价（0=与游客价相同）',
  `level_price` text COMMENT '会员等级独立价，JSON：{等级id:价格}，仅当低于当前价时生效',
  `level_disable` tinyint(1) NOT NULL DEFAULT '0' COMMENT '禁用会员等级折扣：0否，1是',
  `wholesale` text COMMENT '批发价档位，JSON数组：[{num:10,price:9.5}]，取满足数量的最高档',
  `stock` int(11) NOT NULL DEFAULT '0' COMMENT '库存：自动发货商品=未售卡密数（实时口径，不维护此字段）；手动发货商品stock大于0时限量、等于0时不限量',
  `inventory_hidden` tinyint(1) NOT NULL DEFAULT '0' COMMENT '隐藏库存：0否，1是',
  `delivery_way` tinyint(1) NOT NULL DEFAULT '0' COMMENT '发货方式：0自动发货，1手动发货',
  `delivery_auto_mode` tinyint(1) NOT NULL DEFAULT '0' COMMENT '自动发卡顺序：0旧卡先发，1随机发卡，2新卡先发',
  `delivery_message` varchar(500) DEFAULT NULL COMMENT '手动发货提示/付款即发货内容',
  `delivery_auto` tinyint(1) NOT NULL DEFAULT '0' COMMENT '手动发货商品付款即发货：0否，1是（发货内容取delivery_message）',
  `contact_type` tinyint(1) NOT NULL DEFAULT '0' COMMENT '联系方式：0任意，1手机，2邮箱，3QQ',
  `password_status` tinyint(1) NOT NULL DEFAULT '0' COMMENT '游客查单方式：0使用联系方式，1买家自设查询密码',
  `coupon` tinyint(1) NOT NULL DEFAULT '1' COMMENT '允许使用优惠券：0否，1是',
  `draft_status` tinyint(1) NOT NULL DEFAULT '0' COMMENT '卡密预选：0关闭，1买家可选具体卡密（仅自动发货）',
  `draft_premium` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '预选加价：元/件，选定卡密后单件加收',
  `only_user` tinyint(1) NOT NULL DEFAULT '0' COMMENT '仅限会员购买：0否，1是',
  `purchase_count` int(11) NOT NULL DEFAULT '0' COMMENT '限购数量（按件数）：0不限',
  `minimum` int(11) NOT NULL DEFAULT '1' COMMENT '单次最少购买数量',
  `maximum` int(11) NOT NULL DEFAULT '0' COMMENT '单次最多购买数量：0不限',
  `seckill_status` tinyint(1) NOT NULL DEFAULT '0' COMMENT '秒杀：0关闭，1开启',
  `seckill_start_time` bigint DEFAULT NULL COMMENT '秒杀开始时间',
  `seckill_end_time` bigint DEFAULT NULL COMMENT '秒杀结束时间',
  `seckill_price` decimal(10,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '秒杀价（秒杀时间窗内替代游客价/会员价）',
  `send_email` tinyint(1) NOT NULL DEFAULT '0' COMMENT '发货后邮件通知买家：0否，1是（联系方式为邮箱时生效）',
  `recommend` tinyint(1) NOT NULL DEFAULT '0' COMMENT '推荐商品：0否，1是',
  `sort` int(11) NOT NULL DEFAULT '0' COMMENT '排序（越大越靠前）',
  `status` tinyint(1) NOT NULL DEFAULT '1' COMMENT '状态：0下架，1上架',
  `sales` int(11) NOT NULL DEFAULT '0' COMMENT '累计销量（件）',
  `create_time` bigint NOT NULL DEFAULT '0' COMMENT '创建时间',
  `update_time` bigint NOT NULL DEFAULT '0' COMMENT '更新时间',
  PRIMARY KEY (`id`),
  KEY `idx_category_sort` (`category_id`,`sort`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='店铺商品';

-- ----------------------------------------------------------------------
-- 2.1 商品规格（SKU）
-- price语义：-1跟随商品价格链（游客价/会员价/等级/批发全生效）；>=0为该规格一口价（仍吃会员等级折扣，秒杀价保持最高优先）
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `zz_shop_commodity_sku` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'ID',
  `commodity_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '商品ID',
  `name` varchar(64) NOT NULL DEFAULT '' COMMENT '规格名称（如：月卡/季卡）',
  `price` decimal(10,2) NOT NULL DEFAULT '-1.00' COMMENT '规格价：-1跟随商品价格链，>=0一口价',
  `sort` int(11) NOT NULL DEFAULT '0' COMMENT '排序（越大越靠前）',
  `status` tinyint(1) NOT NULL DEFAULT '1' COMMENT '状态：0停用，1启用',
  `create_time` bigint NOT NULL DEFAULT '0' COMMENT '创建时间',
  `update_time` bigint NOT NULL DEFAULT '0' COMMENT '更新时间',
  PRIMARY KEY (`id`),
  KEY `idx_commodity_status` (`commodity_id`,`status`,`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='店铺商品规格';

-- ----------------------------------------------------------------------
-- 3. 卡密
-- 取卡在同一事务内 lock(true) 锁定候选行后落定，杜绝同一张卡卖给两个订单
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `zz_shop_card` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'ID',
  `commodity_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '商品ID',
  `sku_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '规格ID：0无规格商品',
  `file_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '文件卡ID：0文本卡密',
  `secret` varchar(1000) NOT NULL DEFAULT '' COMMENT '卡密内容（一行一条）',
  `status` tinyint(1) NOT NULL DEFAULT '0' COMMENT '状态：0未出售，1已出售，2已锁定',
  `order_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '售出所属订单ID',
  `purchase_time` bigint DEFAULT NULL COMMENT '售出时间',
  `note` varchar(64) NOT NULL DEFAULT '' COMMENT '备注',
  `create_time` bigint NOT NULL DEFAULT '0' COMMENT '添加时间',
  `update_time` bigint NOT NULL DEFAULT '0' COMMENT '更新时间',
  PRIMARY KEY (`id`),
  KEY `idx_commodity_status` (`commodity_id`,`status`),
  KEY `idx_commodity_sku_status` (`commodity_id`,`sku_id`,`status`),
  KEY `idx_order_id` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='店铺卡密';

-- ----------------------------------------------------------------------
-- 4. 优惠券（仅限单件订单使用；可多次使用直至次数耗尽）
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `zz_shop_coupon` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'ID',
  `code` varchar(32) NOT NULL DEFAULT '' COMMENT '券码',
  `commodity_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '限定商品ID：0不限定商品',
  `category_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '限定分类ID（仅商品ID为0时生效）：0全部分类',
  `mode` tinyint(1) NOT NULL DEFAULT '0' COMMENT '抵扣模式：0固定金额，1按单价百分比抵扣',
  `money` decimal(10,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '模式0=抵扣金额(元)；模式1=抵扣百分比(1-99)',
  `life` int(11) NOT NULL DEFAULT '1' COMMENT '总可用次数',
  `use_life` int(11) NOT NULL DEFAULT '0' COMMENT '已使用次数',
  `expire_time` bigint DEFAULT NULL COMMENT '过期时间，NULL为永久',
  `status` tinyint(1) NOT NULL DEFAULT '1' COMMENT '状态：0停用，1启用',
  `is_personal` tinyint unsigned NOT NULL DEFAULT 0 COMMENT '是否专属券：1仅授权会员可用',
  `note` varchar(64) NOT NULL DEFAULT '' COMMENT '备注',
  `create_time` bigint NOT NULL DEFAULT '0' COMMENT '创建时间',
  `update_time` bigint NOT NULL DEFAULT '0' COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_code` (`code`),
  KEY `idx_commodity_id` (`commodity_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='店铺优惠券';

-- 会员个人优惠券：券表专属标志是归属约束的权威，持有记录丢失时拒绝使用。
CREATE TABLE IF NOT EXISTS `zz_shop_user_coupon` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `coupon_id` int unsigned NOT NULL COMMENT '共享券ID',
  `user_id` int unsigned NOT NULL COMMENT '持有会员ID',
  `status` tinyint(1) NOT NULL DEFAULT 0 COMMENT '状态：0可用，1已核销',
  `order_id` int unsigned NOT NULL DEFAULT 0 COMMENT '核销订单ID：0未核销',
  `use_time` bigint DEFAULT NULL COMMENT '核销时间',
  `create_time` bigint NOT NULL DEFAULT 0 COMMENT '发放时间',
  `update_time` bigint NOT NULL DEFAULT 0 COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_coupon_user` (`coupon_id`,`user_id`),
  KEY `idx_user_status` (`user_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='会员个人优惠券';

-- ----------------------------------------------------------------------
-- 5. 订单
-- status：0待支付 1已支付（待发货） 2已发货（完成） 3已关闭 4待确认退款 5已退款
-- 商品名/封面/支付名/规格名为下单时快照，后续改动商品不影响历史订单
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `zz_shop_order` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'ID',
  `trade_no` char(18) NOT NULL DEFAULT '' COMMENT '订单号（18位随机数字）',
  `request_no` varchar(32) NOT NULL DEFAULT '' COMMENT '下单幂等号（前端每次下单生成，重复提交返回原订单）',
  `user_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '买家会员ID：0游客',
  `commodity_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '商品ID',
  `commodity_name` varchar(120) NOT NULL DEFAULT '' COMMENT '商品名称快照',
  `commodity_cover` varchar(255) NOT NULL DEFAULT '' COMMENT '商品封面快照',
  `sku_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '规格ID：0无规格',
  `sku_name` varchar(64) NOT NULL DEFAULT '' COMMENT '规格名称快照',
  `card_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '预选卡密ID：0随机发卡',
  `card_num` int(11) NOT NULL DEFAULT '1' COMMENT '购买数量（件）',
  `unit_price` decimal(10,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '成交单价',
  `amount` decimal(10,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '商品金额（单价x数量-优惠）',
  `coupon_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '使用的优惠券ID：0未使用',
  `coupon_money` decimal(10,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '优惠券抵扣金额',
  `pay_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '支付方式ID',
  `pay_name` varchar(32) NOT NULL DEFAULT '' COMMENT '支付方式名称快照',
  `pay_cost` decimal(10,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '支付手续费',
  `pay_amount` decimal(10,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '应付金额（商品金额+手续费）',
  `pay_trade_no` varchar(64) NOT NULL DEFAULT '' COMMENT '支付平台流水号',
  `status` tinyint(1) NOT NULL DEFAULT '0' COMMENT '状态：0待支付，1已支付，2已发货，3已关闭',
  `secret` longtext COMMENT '发货内容（卡密）',
  `query_password` varchar(32) NOT NULL DEFAULT '' COMMENT '订单查询密码',
  `query_mode` tinyint(1) NOT NULL DEFAULT '1' COMMENT '游客查单凭证：0联系方式，1查询密码（下单时快照商品开关）',
  `purchase_data` text NULL COMMENT '购买字段及填写值快照 JSON',
  `contact` varchar(64) NOT NULL DEFAULT '' COMMENT '买家联系方式',
  `from` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '推广人会员ID：0无',
  `rebate` decimal(10,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '推广佣金（已支付订单支付时已入推广人余额）',
  `ip` varchar(64) NOT NULL DEFAULT '' COMMENT '下单IP',
  `device` tinyint(1) NOT NULL DEFAULT '0' COMMENT '下单设备：0电脑，1手机，2平板',
  `create_time` bigint NOT NULL DEFAULT '0' COMMENT '下单时间',
  `update_time` bigint NOT NULL DEFAULT '0' COMMENT '更新时间',
  `pay_time` bigint DEFAULT NULL COMMENT '支付时间',
  `delivery_time` bigint DEFAULT NULL COMMENT '发货时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_trade_no` (`trade_no`),
  UNIQUE KEY `uk_request_no` (`request_no`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_commodity_id` (`commodity_id`),
  KEY `idx_status_create` (`status`,`create_time`),
  KEY `idx_contact` (`contact`),
  KEY `idx_from` (`from`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='店铺订单';

-- ----------------------------------------------------------------------
-- 6. 支付方式
-- type：0余额（系统内置，id=1，不可删除） 1易支付协议
-- config：JSON，易支付含 api_url / pid / key；channel：易支付通道 alipay/wxpay/qqpay
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `zz_shop_pay` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'ID',
  `name` varchar(32) NOT NULL DEFAULT '' COMMENT '支付名称',
  `code` varchar(32) NOT NULL DEFAULT '' COMMENT '支付代码（唯一）',
  `type` tinyint(1) NOT NULL DEFAULT '1' COMMENT '类型：0余额，1易支付协议',
  `icon` varchar(255) NOT NULL DEFAULT '' COMMENT '图标（通用相对路径）',
  `config` text COMMENT '渠道配置（JSON）',
  `channel` varchar(20) NOT NULL DEFAULT 'alipay' COMMENT '易支付通道：alipay/wxpay/qqpay',
  `cost` decimal(10,3) UNSIGNED NOT NULL DEFAULT '0.000' COMMENT '手续费',
  `cost_type` tinyint(1) NOT NULL DEFAULT '0' COMMENT '手续费模式：0每笔固定(元)，1百分比(%)',
  `min_amount` decimal(10,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '单笔最低支付金额：0不限',
  `max_amount` decimal(10,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '单笔最高支付金额：0不限',
  `status` tinyint(1) NOT NULL DEFAULT '1' COMMENT '状态：0停用，1启用',
  `sort` int(11) NOT NULL DEFAULT '0' COMMENT '排序（越小越靠前）',
  `create_time` bigint NOT NULL DEFAULT '0' COMMENT '创建时间',
  `update_time` bigint NOT NULL DEFAULT '0' COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='店铺支付方式';

-- ----------------------------------------------------------------------
-- 7. 会员
-- 累计充值(成长值) = 充值本金 + 已支付订单商品金额，驱动会员等级
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `zz_shop_user` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'ID',
  `username` varchar(32) NOT NULL DEFAULT '' COMMENT '用户名',
  `email` varchar(128) NOT NULL DEFAULT '' COMMENT '邮箱',
  `phone` varchar(16) NOT NULL DEFAULT '' COMMENT '手机号',
  `password` varchar(70) NOT NULL DEFAULT '' COMMENT '登录密码（bcrypt）',
  `avatar` varchar(255) NOT NULL DEFAULT '' COMMENT '头像（通用相对路径）',
  `balance` decimal(14,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '余额',
  `total_recharge` decimal(14,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '累计充值（成长值）',
  `level_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '会员等级ID：0默认等级',
  `pid` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '推广上级会员ID：0无',
  `invite_code` varchar(12) NOT NULL DEFAULT '' COMMENT '推广码',
  `alipay` varchar(64) NOT NULL DEFAULT '' COMMENT '支付宝收款账号',
  `wechat` varchar(64) NOT NULL DEFAULT '' COMMENT '微信收款账号',
  `usdt` varchar(128) NOT NULL DEFAULT '' COMMENT 'USDT钱包地址',
  `status` tinyint(1) NOT NULL DEFAULT '1' COMMENT '状态：0封禁，1正常',
  `login_time` bigint DEFAULT NULL COMMENT '最近登录时间',
  `login_ip` varchar(64) NOT NULL DEFAULT '' COMMENT '最近登录IP',
  `withdraw_pwd_fail_count` int unsigned NOT NULL DEFAULT 0 COMMENT '提现密码连续验证失败次数',
  `withdraw_pwd_lock_until` bigint unsigned NOT NULL DEFAULT 0 COMMENT '提现密码锁定截止时间（秒）',
  `create_time` bigint NOT NULL DEFAULT '0' COMMENT '注册时间',
  `update_time` bigint NOT NULL DEFAULT '0' COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_username` (`username`),
  UNIQUE KEY `uk_invite_code` (`invite_code`),
  KEY `idx_email` (`email`),
  KEY `idx_pid` (`pid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='店铺会员';

-- ----------------------------------------------------------------------
-- 8. 会员等级
-- discount：折扣百分比（100=不打折，95=95折）；commission：推广佣金百分比（按下级实付商品金额）
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `zz_shop_user_level` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'ID',
  `name` varchar(32) NOT NULL DEFAULT '' COMMENT '等级名称',
  `recharge` decimal(14,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '达到该等级所需累计充值',
  `discount` decimal(5,2) UNSIGNED NOT NULL DEFAULT '100.00' COMMENT '购物折扣百分比：100不打折',
  `commission` decimal(5,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '推广佣金百分比',
  `sort` int(11) NOT NULL DEFAULT '0' COMMENT '排序（越小等级越低）',
  `status` tinyint(1) NOT NULL DEFAULT '1' COMMENT '状态：0停用，1启用',
  `create_time` bigint NOT NULL DEFAULT '0' COMMENT '创建时间',
  `update_time` bigint NOT NULL DEFAULT '0' COMMENT '更新时间',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='店铺会员等级';

INSERT INTO `zz_shop_user_level` (`id`, `name`, `recharge`, `discount`, `commission`, `sort`, `status`, `create_time`, `update_time`) VALUES
(1, '普通会员', 0.00, 100.00, 3.00, 1, 1, 1790000000, 1790000000),
(2, '白银会员', 100.00, 98.00, 5.00, 2, 1, 1790000000, 1790000000),
(3, '黄金会员', 500.00, 95.00, 8.00, 3, 1, 1790000000, 1790000000),
(4, '至尊会员', 2000.00, 90.00, 12.00, 4, 1, 1790000000, 1790000000)
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`);

-- ----------------------------------------------------------------------
-- 9. 余额流水（任何余额变动必须同时写一条流水，余额=流水累加可审计）
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `zz_shop_user_bill` (
  `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'ID',
  `user_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '会员ID',
  `amount` decimal(14,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '变动金额',
  `balance` decimal(14,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '变动后余额',
  `type` tinyint(1) NOT NULL DEFAULT '1' COMMENT '类型：0支出，1收入',
  `scene` varchar(20) NOT NULL DEFAULT '' COMMENT '场景：order购物，recharge充值，gift充值赠送，commission推广佣金，withdraw提现，withdraw_refund提现退回，adjust后台调整',
  `log` varchar(200) NOT NULL DEFAULT '' COMMENT '说明',
  `relation_id` bigint UNSIGNED NOT NULL DEFAULT '0' COMMENT '关联单据ID（订单/充值单/提现单）',
  `create_time` bigint NOT NULL DEFAULT '0' COMMENT '创建时间',
  `update_time` bigint NOT NULL DEFAULT '0' COMMENT '更新时间',
  PRIMARY KEY (`id`),
  KEY `idx_user_time` (`user_id`,`create_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='店铺余额流水';

-- ----------------------------------------------------------------------
-- 10. 充值单
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `zz_shop_user_recharge` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'ID',
  `trade_no` char(18) NOT NULL DEFAULT '' COMMENT '充值单号（18位随机数字）',
  `user_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '会员ID',
  `amount` decimal(10,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '充值本金',
  `gift` decimal(10,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '充值赠送金额（到账时计算）',
  `pay_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '支付方式ID',
  `pay_name` varchar(32) NOT NULL DEFAULT '' COMMENT '支付方式名称快照',
  `pay_cost` decimal(10,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '支付手续费',
  `pay_amount` decimal(10,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '应付金额（本金+手续费）',
  `pay_trade_no` varchar(64) NOT NULL DEFAULT '' COMMENT '支付平台流水号',
  `status` tinyint(1) NOT NULL DEFAULT '0' COMMENT '状态：0未支付，1已支付',
  `ip` varchar(64) NOT NULL DEFAULT '' COMMENT '下单IP',
  `create_time` bigint NOT NULL DEFAULT '0' COMMENT '创建时间',
  `update_time` bigint NOT NULL DEFAULT '0' COMMENT '更新时间',
  `pay_time` bigint DEFAULT NULL COMMENT '支付时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_trade_no` (`trade_no`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='店铺充值单';

-- ----------------------------------------------------------------------
-- 11. 提现申请（申请时立即扣余额，驳回时退回）
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `zz_shop_withdraw` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'ID',
  `trade_no` char(16) NOT NULL DEFAULT '' COMMENT '提现单号',
  `user_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '会员ID',
  `amount` decimal(14,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '申请金额',
  `fee` decimal(14,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '手续费',
  `real_amount` decimal(14,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '实际到账金额',
  `type` tinyint(1) NOT NULL DEFAULT '0' COMMENT '收款方式：0支付宝，1微信，2USDT',
  `account` varchar(128) NOT NULL DEFAULT '' COMMENT '收款账号快照',
  `status` tinyint(1) NOT NULL DEFAULT '0' COMMENT '状态：0处理中，1已打款，2已驳回',
  `message` varchar(128) NOT NULL DEFAULT '' COMMENT '处理备注/驳回原因',
  `create_time` bigint NOT NULL DEFAULT '0' COMMENT '申请时间',
  `update_time` bigint NOT NULL DEFAULT '0' COMMENT '处理时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_trade_no` (`trade_no`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='店铺提现申请';

-- ----------------------------------------------------------------------
-- 12. 工单
-- status：0待客服（用户最后发言） 1待用户（客服最后发言） 2已解决 3已关闭
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `zz_shop_ticket` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'ID',
  `ticket_no` char(16) NOT NULL DEFAULT '' COMMENT '工单编号',
  `user_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '会员ID',
  `username` varchar(32) NOT NULL DEFAULT '' COMMENT '会员名快照',
  `type` tinyint(1) NOT NULL DEFAULT '0' COMMENT '类型：0售前咨询，1售后支持',
  `priority` tinyint(1) NOT NULL DEFAULT '1' COMMENT '优先级：0低，1中，2高',
  `status` tinyint(1) NOT NULL DEFAULT '0' COMMENT '状态：0待客服，1待用户，2已解决，3已关闭',
  `title` varchar(100) NOT NULL DEFAULT '' COMMENT '标题',
  `order_trade_no` varchar(18) NOT NULL DEFAULT '' COMMENT '关联订单号',
  `last_content` varchar(255) NOT NULL DEFAULT '' COMMENT '最后回复摘要',
  `last_sender` tinyint(1) NOT NULL DEFAULT '0' COMMENT '最后发言方：0用户，1客服',
  `last_time` bigint NOT NULL DEFAULT '0' COMMENT '最后回复时间',
  `user_unread` int(11) NOT NULL DEFAULT '0' COMMENT '用户未读数',
  `manage_unread` int(11) NOT NULL DEFAULT '0' COMMENT '客服未读数',
  `create_time` bigint NOT NULL DEFAULT '0' COMMENT '创建时间',
  `update_time` bigint NOT NULL DEFAULT '0' COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_ticket_no` (`ticket_no`),
  KEY `idx_user_status` (`user_id`,`status`),
  KEY `idx_manage_status` (`status`,`last_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='店铺工单';

-- ----------------------------------------------------------------------
-- 13. 工单消息
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `zz_shop_ticket_message` (
  `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'ID',
  `ticket_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '工单ID',
  `sender` tinyint(1) NOT NULL DEFAULT '0' COMMENT '发送方：0用户，1客服',
  `sender_name` varchar(32) NOT NULL DEFAULT '' COMMENT '发送方名称快照',
  `content` text COMMENT '消息内容',
  `create_time` bigint NOT NULL DEFAULT '0' COMMENT '发送时间',
  PRIMARY KEY (`id`),
  KEY `idx_ticket_id` (`ticket_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='店铺工单消息';

-- ----------------------------------------------------------------------
-- 14. 站内消息（后台群发）+ 15. 会员消息已读关联
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `zz_shop_message` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'ID',
  `title` varchar(100) NOT NULL DEFAULT '' COMMENT '标题',
  `content` text COMMENT '内容',
  `audience` tinyint(1) NOT NULL DEFAULT '0' COMMENT '接收范围：0全体会员，1指定等级，2指定会员',
  `audience_name` varchar(64) NOT NULL DEFAULT '' COMMENT '接收范围名称快照',
  `recipient_count` int(11) NOT NULL DEFAULT '0' COMMENT '发送时接收人数',
  `manage_name` varchar(32) NOT NULL DEFAULT '' COMMENT '发送管理员名称快照',
  `create_time` bigint NOT NULL DEFAULT '0' COMMENT '发送时间',
  `update_time` bigint NOT NULL DEFAULT '0' COMMENT '更新时间',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='店铺站内消息';

CREATE TABLE IF NOT EXISTS `zz_shop_user_message` (
  `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'ID',
  `message_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '消息ID',
  `user_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '接收会员ID',
  `read_time` bigint DEFAULT NULL COMMENT '首次阅读时间，NULL为未读',
  `create_time` bigint NOT NULL DEFAULT '0' COMMENT '接收时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_message_user` (`message_id`,`user_id`),
  KEY `idx_user_read` (`user_id`,`read_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='店铺会员消息';

-- ----------------------------------------------------------------------
-- 16. 店铺配置（复用 zz_system_config，读写走 get_setting/set_setting）
-- ----------------------------------------------------------------------
INSERT INTO `zz_system_config` (`k`, `v`) VALUES
('shop_name', '至尊云店铺'),
('shop_notice', '<p>欢迎光临至尊云店铺，全场商品自动发货，购买后即时到账。如遇问题请联系客服。</p>'),
('shop_service_qq', ''),
('shop_service_url', ''),
('shop_keywords', '发卡,自动发货,卡密'),
('shop_registered', '1'),
('shop_guest_buy', '1'),
('shop_order_captcha', '0'),
('shop_purchase_form_enable', '0'),
('shop_order_close_minutes', '30'),
('shop_recharge_min', '1'),
('shop_recharge_max', '5000'),
('shop_recharge_welfare', ''),
('shop_promote_enable', '1'),
('shop_withdraw_enable', '1'),
('shop_withdraw_min', '10'),
('shop_withdraw_fee', '0'),
('shop_withdraw_types', '0,1'),
('web_theme', 'cloud'),
('web_theme_config', '{}')
ON DUPLICATE KEY UPDATE `k` = `k`;

-- ----------------------------------------------------------------------
-- 17. 后台菜单（菜单自增从269起，避开已有250-268）
-- ----------------------------------------------------------------------
UPDATE `zz_system_menu` SET `sort` = 99 WHERE `id` = 250;

INSERT INTO `zz_system_menu` (`id`, `pid`, `title`, `icon`, `href`, `target`, `sort`, `status`, `remark`, `create_time`, `update_time`) VALUES
(269, 0, '发卡管理', 'fa fa-shopping-bag', '', '_self', 0, 1, '', 1790000000, 1790000000),
(270, 269, '商品管理', 'fa fa-cube', 'shop.commodity/index', '_self', 1, 1, '', 1790000000, 1790000000),
(271, 269, '商品分类', 'fa fa-th-large', 'shop.category/index', '_self', 2, 1, '', 1790000000, 1790000000),
(272, 269, '卡密管理', 'fa fa-credit-card', 'shop.card/index', '_self', 3, 1, '', 1790000000, 1790000000),
(273, 269, '订单管理', 'fa fa-list-alt', 'shop.order/index', '_self', 4, 1, '', 1790000000, 1790000000),
(274, 269, '优惠券', 'fa fa-ticket', 'shop.coupon/index', '_self', 5, 1, '', 1790000000, 1790000000),
(275, 0, '会员管理', 'fa fa-users', '', '_self', 1, 1, '', 1790000000, 1790000000),
(276, 275, '会员列表', 'fa fa-user', 'shop.user/index', '_self', 1, 1, '', 1790000000, 1790000000),
(277, 275, '会员等级', 'fa fa-level-up', 'shop.level/index', '_self', 2, 1, '', 1790000000, 1790000000),
(278, 275, '充值记录', 'fa fa-money', 'shop.recharge/index', '_self', 3, 1, '', 1790000000, 1790000000),
(279, 275, '提现管理', 'fa fa-exchange', 'shop.withdraw/index', '_self', 4, 1, '', 1790000000, 1790000000),
(280, 0, '互动管理', 'fa fa-comments', '', '_self', 2, 1, '', 1790000000, 1790000000),
(281, 280, '工单管理', 'fa fa-commenting', 'shop.ticket/index', '_self', 1, 1, '', 1790000000, 1790000000),
(282, 280, '消息群发', 'fa fa-envelope', 'shop.message/index', '_self', 2, 1, '', 1790000000, 1790000000),
(283, 0, '店铺设置', 'fa fa-cogs', '', '_self', 3, 1, '', 1790000000, 1790000000),
(284, 283, '支付方式', 'fa fa-credit-card-alt', 'shop.pay/index', '_self', 1, 1, '', 1790000000, 1790000000),
(285, 283, '店铺配置', 'fa fa-wrench', 'shop.config/edit', '_self', 2, 1, '', 1790000000, 1790000000)
ON DUPLICATE KEY UPDATE `title` = VALUES(`title`), `icon` = VALUES(`icon`), `href` = VALUES(`href`), `pid` = VALUES(`pid`), `sort` = VALUES(`sort`);

-- ----------------------------------------------------------------------
-- 18. 权限节点（节点自增从109起）。角色1（管理员）的auth是显式节点ID列表，
--     必须把新节点追加进去，否则超管登录后看不到发卡菜单
-- ----------------------------------------------------------------------
INSERT INTO `zz_system_node` (`id`, `node`, `title`, `type`, `is_auth`, `create_time`, `update_time`) VALUES
(109, 'shop.category', '商品分类', 1, 1, 1790000000, 1790000000),
(110, 'shop.category/index', '列表', 2, 1, 1790000000, 1790000000),
(111, 'shop.category/add', '添加', 2, 1, 1790000000, 1790000000),
(112, 'shop.category/edit', '编辑', 2, 1, 1790000000, 1790000000),
(113, 'shop.category/del', '删除', 2, 1, 1790000000, 1790000000),
(114, 'shop.category/status', '状态', 2, 1, 1790000000, 1790000000),
(115, 'shop.category/sort', '排序', 2, 1, 1790000000, 1790000000),
(116, 'shop.commodity', '商品管理', 1, 1, 1790000000, 1790000000),
(117, 'shop.commodity/index', '列表', 2, 1, 1790000000, 1790000000),
(118, 'shop.commodity/add', '添加', 2, 1, 1790000000, 1790000000),
(119, 'shop.commodity/edit', '编辑', 2, 1, 1790000000, 1790000000),
(120, 'shop.commodity/del', '删除', 2, 1, 1790000000, 1790000000),
(121, 'shop.commodity/status', '状态', 2, 1, 1790000000, 1790000000),
(122, 'shop.commodity/sort', '排序', 2, 1, 1790000000, 1790000000),
(123, 'shop.card', '卡密管理', 1, 1, 1790000000, 1790000000),
(124, 'shop.card/index', '列表', 2, 1, 1790000000, 1790000000),
(125, 'shop.card/add', '添加卡密', 2, 1, 1790000000, 1790000000),
(126, 'shop.card/import', '批量导入', 2, 1, 1790000000, 1790000000),
(127, 'shop.card/export', '导出', 2, 1, 1790000000, 1790000000),
(128, 'shop.card/del', '删除', 2, 1, 1790000000, 1790000000),
(129, 'shop.card/lock', '锁定', 2, 1, 1790000000, 1790000000),
(130, 'shop.order', '订单管理', 1, 1, 1790000000, 1790000000),
(131, 'shop.order/index', '列表', 2, 1, 1790000000, 1790000000),
(132, 'shop.order/detail', '详情', 2, 1, 1790000000, 1790000000),
(133, 'shop.order/deliver', '发货', 2, 1, 1790000000, 1790000000),
(134, 'shop.order/close', '关闭订单', 2, 1, 1790000000, 1790000000),
(135, 'shop.order/export', '导出', 2, 1, 1790000000, 1790000000),
(136, 'shop.order/del', '删除', 2, 1, 1790000000, 1790000000),
(137, 'shop.coupon', '优惠券', 1, 1, 1790000000, 1790000000),
(138, 'shop.coupon/index', '列表', 2, 1, 1790000000, 1790000000),
(139, 'shop.coupon/add', '生成', 2, 1, 1790000000, 1790000000),
(140, 'shop.coupon/edit', '编辑', 2, 1, 1790000000, 1790000000),
(141, 'shop.coupon/del', '删除', 2, 1, 1790000000, 1790000000),
(142, 'shop.coupon/status', '状态', 2, 1, 1790000000, 1790000000),
(143, 'shop.pay', '支付方式', 1, 1, 1790000000, 1790000000),
(144, 'shop.pay/index', '列表', 2, 1, 1790000000, 1790000000),
(145, 'shop.pay/add', '添加', 2, 1, 1790000000, 1790000000),
(146, 'shop.pay/edit', '编辑', 2, 1, 1790000000, 1790000000),
(147, 'shop.pay/del', '删除', 2, 1, 1790000000, 1790000000),
(148, 'shop.pay/status', '状态', 2, 1, 1790000000, 1790000000),
(149, 'shop.pay/sort', '排序', 2, 1, 1790000000, 1790000000),
(150, 'shop.user', '会员列表', 1, 1, 1790000000, 1790000000),
(151, 'shop.user/index', '列表', 2, 1, 1790000000, 1790000000),
(152, 'shop.user/edit', '编辑', 2, 1, 1790000000, 1790000000),
(153, 'shop.user/del', '删除', 2, 1, 1790000000, 1790000000),
(154, 'shop.user/status', '状态', 2, 1, 1790000000, 1790000000),
(155, 'shop.user/adjust', '余额调整', 2, 1, 1790000000, 1790000000),
(156, 'shop.level', '会员等级', 1, 1, 1790000000, 1790000000),
(157, 'shop.level/index', '列表', 2, 1, 1790000000, 1790000000),
(158, 'shop.level/add', '添加', 2, 1, 1790000000, 1790000000),
(159, 'shop.level/edit', '编辑', 2, 1, 1790000000, 1790000000),
(160, 'shop.level/del', '删除', 2, 1, 1790000000, 1790000000),
(161, 'shop.level/status', '状态', 2, 1, 1790000000, 1790000000),
(162, 'shop.level/sort', '排序', 2, 1, 1790000000, 1790000000),
(163, 'shop.recharge', '充值记录', 1, 1, 1790000000, 1790000000),
(164, 'shop.recharge/index', '列表', 2, 1, 1790000000, 1790000000),
(165, 'shop.recharge/del', '删除', 2, 1, 1790000000, 1790000000),
(166, 'shop.withdraw', '提现管理', 1, 1, 1790000000, 1790000000),
(167, 'shop.withdraw/index', '列表', 2, 1, 1790000000, 1790000000),
(168, 'shop.withdraw/approve', '打款', 2, 1, 1790000000, 1790000000),
(169, 'shop.withdraw/reject', '驳回', 2, 1, 1790000000, 1790000000),
(170, 'shop.withdraw/del', '删除', 2, 1, 1790000000, 1790000000),
(171, 'shop.ticket', '工单管理', 1, 1, 1790000000, 1790000000),
(172, 'shop.ticket/index', '列表', 2, 1, 1790000000, 1790000000),
(173, 'shop.ticket/detail', '详情', 2, 1, 1790000000, 1790000000),
(174, 'shop.ticket/reply', '回复', 2, 1, 1790000000, 1790000000),
(175, 'shop.ticket/close', '关闭工单', 2, 1, 1790000000, 1790000000),
(176, 'shop.ticket/del', '删除', 2, 1, 1790000000, 1790000000),
(177, 'shop.message', '消息群发', 1, 1, 1790000000, 1790000000),
(178, 'shop.message/index', '列表', 2, 1, 1790000000, 1790000000),
(179, 'shop.message/add', '发送', 2, 1, 1790000000, 1790000000),
(180, 'shop.message/del', '删除', 2, 1, 1790000000, 1790000000),
(181, 'shop.config', '店铺配置', 1, 1, 1790000000, 1790000000),
(182, 'shop.config/edit', '编辑', 2, 1, 1790000000, 1790000000)
ON DUPLICATE KEY UPDATE `node` = `node`;

UPDATE `zz_system_role`
SET `auth` = CONCAT(`auth`, ',109,110,111,112,113,114,115,116,117,118,119,120,121,122,123,124,125,126,127,128,129,130,131,132,133,134,135,136,137,138,139,140,141,142,143,144,145,146,147,148,149,150,151,152,153,154,155,156,157,158,159,160,161,162,163,164,165,166,167,168,169,170,171,172,173,174,175,176,177,178,179,180,181,182')
WHERE `id` = 1 AND NOT FIND_IN_SET('109', `auth`);

-- 18.1 店铺Logo标题默认改为店铺名（仅原值为ZzAdmin时替换，避免覆盖用户自定义）
UPDATE `zz_system_config` SET `v` = '至尊云店铺' WHERE `k` = 'logo_title' AND `v` = 'ZzAdmin';
UPDATE `zz_system_config` SET `v` = '至尊云店铺 - 极速自动发卡' WHERE `k` = 'title' AND `v` = 'ZzAdmin';
UPDATE `zz_system_config` SET `v` = '发卡,自动发货,卡密店铺' WHERE `k` = 'keywords' AND `v` = 'ZzAdmin';
UPDATE `zz_system_config` SET `v` = '至尊云店铺 - 极速自动发卡平台' WHERE `k` = 'description' AND `v` = 'ZzAdmin';

-- 19. 内置支付方式（余额=系统保留行，id必须为1）+ 演示分类/商品/卡密（可删）
-- ----------------------------------------------------------------------
INSERT INTO `zz_shop_pay` (`id`, `name`, `code`, `type`, `icon`, `config`, `channel`, `cost`, `cost_type`, `min_amount`, `max_amount`, `status`, `sort`, `create_time`, `update_time`) VALUES
(1, '余额', '#balance', 0, '', '', '', '0.000', 0, '0.00', '0.00', 1, 0, 1790000000, 1790000000),
(2, '易支付-支付宝', 'epay_alipay', 1, '', '{\"api_url\":\"http:\\/\\/pay.cn\",\"pid\":\"123456\",\"key\":\"123456\"}', 'alipay', '0.000', 0, '0.00', '0.00', 1, 1, 1790000000, 1796207833),
(3, '易支付-微信', 'epay_wxpay', 1, '', '{\"api_url\":\"http:\\/\\/pay.cn\",\"pid\":\"123456\",\"key\":\"123456\"}', 'wxpay', '0.000', 0, '0.00', '0.00', 1, 2, 1796997700, 1797257285),
(4, '易支付-QQ', 'epay_qqpay', 1, '', '{\"api_url\":\"http:\\/\\/pay.cn\",\"pid\":\"123456\",\"key\":\"123456\"}', 'qqpay', '0.000', 0, '0.00', '0.00', 1, 3, 1796997752, 1797257289);

INSERT INTO `zz_shop_category` (`id`, `pid`, `name`, `sort`, `status`, `create_time`, `update_time`) VALUES
(1, 0, '演示分类', 1, 1, 1790000000, 1790000000)
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`);

INSERT INTO `zz_shop_commodity` (`id`, `category_id`, `name`, `description`, `price`, `user_price`, `delivery_way`, `delivery_auto_mode`, `contact_type`, `password_status`, `coupon`, `minimum`, `status`, `sort`, `create_time`, `update_time`) VALUES
(1, 1, '演示商品（测试用，可删除）', '<p>该商品为系统演示商品，购买后自动发货测试卡密。</p>', 1.00, 0.90, 0, 0, 0, 0, 1, 1, 1, 1, 1790000000, 1790000000)
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`);

INSERT INTO `zz_shop_card` (`commodity_id`, `secret`, `status`, `create_time`, `update_time`) VALUES
(1, 'TEST-CARD-001-A1B2C3', 0, 1790000000, 1790000000),
(1, 'TEST-CARD-002-D4E5F6', 0, 1790000000, 1790000000),
(1, 'TEST-CARD-003-G7H8I9', 0, 1790000000, 1790000000);

-- 20. 整单退款凭证（保留原订单金额与支付流水，退款单独入账）
CREATE TABLE IF NOT EXISTS `zz_shop_order_refund` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `order_id` int unsigned NOT NULL,
  `pay_id` int unsigned NOT NULL,
  `amount` decimal(10,2) unsigned NOT NULL,
  `method` tinyint unsigned NOT NULL COMMENT '0余额退回，1线下确认原路退款',
  `reason` varchar(200) NOT NULL,
  `gateway_no` varchar(64) DEFAULT NULL COMMENT '支付平台退款流水号',
  `admin_id` int unsigned NOT NULL,
  `confirm_admin_id` int unsigned NOT NULL DEFAULT 0,
  `refunded_at` bigint NOT NULL DEFAULT 0,
  `create_time` bigint NOT NULL DEFAULT 0,
  `update_time` bigint NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_order_id` (`order_id`),
  UNIQUE KEY `uk_gateway_refund` (`pay_id`,`gateway_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='商品订单退款';

-- 使用自动分配的节点 ID，避免覆盖已有站点的自定义节点。
INSERT INTO `zz_system_node` (`node`,`title`,`type`,`is_auth`,`create_time`,`update_time`)
SELECT 'shop.order/refund','整单退款',2,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `zz_system_node` WHERE `node` = 'shop.order/refund');
UPDATE `zz_system_role` r JOIN `zz_system_node` n ON n.node = 'shop.order/refund'
SET r.auth = CONCAT_WS(',', NULLIF(r.auth, ''), n.id)
WHERE r.id = 1 AND NOT FIND_IN_SET(n.id, COALESCE(r.auth, ''));

-- 21. 页脚/描述默认值（仅原值为初始模板文案时替换）
-- ----------------------------------------------------------------------
UPDATE `zz_system_config` SET `v` = 'Copyright © <script>document.write((new Date).getFullYear());</script> 至尊云店铺 All Rights Reserved' WHERE `k` = 'footer' AND `v` LIKE '%ZzAdmin%';
UPDATE `zz_system_config` SET `v` = '至尊云店铺' WHERE `k` = 'logo_title' AND `v` = 'ZzAdmin';

-- ----------------------------------------------------------------------
-- 22. 账单管理（会员管理下的只读流水核对页；全新安装后首次登录即生效）
-- ----------------------------------------------------------------------
INSERT INTO `zz_system_menu` (`id`, `pid`, `title`, `icon`, `href`, `target`, `sort`, `status`, `remark`, `create_time`, `update_time`) VALUES
(286, 275, '账单管理', 'fa fa-list-ul', 'shop.bill/index', '_self', 5, 1, '', 1790000000, 1790000000)
ON DUPLICATE KEY UPDATE `title` = VALUES(`title`), `icon` = VALUES(`icon`), `href` = VALUES(`href`), `pid` = VALUES(`pid`), `sort` = VALUES(`sort`);

-- 节点用自动分配ID（避免覆盖已有站点的自定义节点），三个节点同批授权给超管角色
INSERT INTO `zz_system_node` (`node`,`title`,`type`,`is_auth`,`create_time`,`update_time`)
SELECT t.node, t.title, 2, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP() FROM (
    SELECT 'shop.bill' AS node, '账单管理' AS title
    UNION ALL SELECT 'shop.bill/index', '列表'
    UNION ALL SELECT 'shop.bill/export', '导出'
) t
WHERE NOT EXISTS (SELECT 1 FROM `zz_system_node` n WHERE n.node = t.node);
UPDATE `zz_system_role` r JOIN `zz_system_node` n ON n.node IN ('shop.bill', 'shop.bill/index', 'shop.bill/export')
SET r.auth = CONCAT_WS(',', NULLIF(r.auth, ''), n.id)
WHERE r.id = 1 AND NOT FIND_IN_SET(n.id, COALESCE(r.auth, ''));

-- 注册商品规格权限，使用自动分配 ID，不占用现有自定义节点。
INSERT INTO `zz_system_node` (`node`,`title`,`type`,`is_auth`,`create_time`,`update_time`)
SELECT 'shop.commodity/sku', '商品规格', 2, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
WHERE NOT EXISTS (SELECT 1 FROM `zz_system_node` WHERE `node` = 'shop.commodity/sku');
UPDATE `zz_system_role` r JOIN `zz_system_node` n ON n.node = 'shop.commodity/sku'
SET r.auth = CONCAT_WS(',', NULLIF(r.auth, ''), n.id)
WHERE r.id = 1 AND NOT FIND_IN_SET(n.id, COALESCE(r.auth, ''));

-- ----------------------------------------------------------------------
-- 文件卡密（交付内容为文件，存站点根目录 storage/cardfile/ 非公开目录，
-- 付款后经 /api/order/file 鉴权下载）
-- ----------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `zz_shop_card_file` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'ID',
  `name` varchar(255) NOT NULL DEFAULT '' COMMENT '原始文件名（买家下载时的交付名）',
  `size` bigint NOT NULL DEFAULT '0' COMMENT '文件大小（字节）',
  `path` varchar(255) NOT NULL DEFAULT '' COMMENT '相对 cardfile 目录的存储路径（系统生成的日期/随机名）',
  `create_time` bigint NOT NULL DEFAULT '0' COMMENT '上传时间',
  `update_time` bigint NOT NULL DEFAULT '0' COMMENT '更新时间',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='店铺文件卡密';

-- 注册导入文件卡权限，使用自动分配 ID，不占用现有自定义节点。
INSERT INTO `zz_system_node` (`node`,`title`,`type`,`is_auth`,`create_time`,`update_time`)
SELECT 'shop.card/file', '导入文件卡', 2, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
WHERE NOT EXISTS (SELECT 1 FROM `zz_system_node` WHERE `node` = 'shop.card/file');
UPDATE `zz_system_role` r JOIN `zz_system_node` n ON n.node = 'shop.card/file'
SET r.auth = CONCAT_WS(',', NULLIF(r.auth, ''), n.id)
WHERE r.id = 1 AND NOT FIND_IN_SET(n.id, COALESCE(r.auth, ''));

-- 节点种子数据已导入后再注册，避免被后续建表或初始化覆盖。
INSERT INTO `zz_system_node` (`node`,`title`,`type`,`is_auth`,`create_time`,`update_time`)
SELECT 'shop.coupon/grant', '定向发券', 2, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
WHERE NOT EXISTS (SELECT 1 FROM `zz_system_node` WHERE `node` = 'shop.coupon/grant');
UPDATE `zz_system_role` r JOIN `zz_system_node` n ON n.node = 'shop.coupon/grant'
SET r.auth = CONCAT_WS(',', NULLIF(r.auth, ''), n.id)
WHERE r.id = 1 AND NOT FIND_IN_SET(n.id, COALESCE(r.auth, ''));

COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;

-- 26. 会员动态口令：先建表再写持久迁移标记，严禁删除或修改标记。
-- 部署前在 .env 的 [ZZ] 设置 TOTP_KEY 为独立随机 32 字节的标准 base64；
-- 安全备份该密钥，丢失后已绑定会员无法验证。TOTP_ENABLED=true 才允许新绑定；
-- 关闭开关不会停用已绑定验证。全站启用 HTTPS，勿记录密钥、二维码及验证码。
CREATE TABLE IF NOT EXISTS `zz_shop_user_totp` (
  `user_id` int unsigned NOT NULL COMMENT '会员ID',
  `secret_cipher` varchar(255) NOT NULL DEFAULT '' COMMENT 'AES-256-GCM 密文',
  `pending_cipher` varchar(255) NOT NULL DEFAULT '' COMMENT '待确认密文',
  `pending_session_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT '发起绑定的会话ID',
  `pending_until` bigint NOT NULL DEFAULT 0 COMMENT '待确认有效期（秒）',
  `last_step` bigint NOT NULL DEFAULT -1 COMMENT '已消费的最大时间步',
  `fail_count` int unsigned NOT NULL DEFAULT 0 COMMENT '连续失败次数',
  `lock_until` bigint NOT NULL DEFAULT 0 COMMENT '锁定截止时间（秒）',
  `create_time` bigint NOT NULL DEFAULT 0 COMMENT '创建时间（秒）',
  `update_time` bigint NOT NULL DEFAULT 0 COMMENT '更新时间（秒）',
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='会员动态口令';
INSERT INTO `zz_system_config` (`k`, `v`)
SELECT 'shop_totp_schema_ready', '1'
WHERE NOT EXISTS (SELECT 1 FROM `zz_system_config` WHERE `k` = 'shop_totp_schema_ready');

-- ----------------------------------------------------------------------
-- 31. 迟到支付异常：订单关闭/待确认退款/已退款后，网关仍回调成功支付。
-- 资金已到账但订单不再发货、不占用库存，必须独立登记对账事实，禁止静默当作重复回调。
-- 登记与支付回调同一事务提交；同一订单同渠道同平台流水只记录一次。
-- 人工流程：运营在支付平台按原渠道原路退款（金额=notify_amount），再在后台
-- “交易管理 → 迟到支付对账”登记平台退款流水号；确属无需退款的必须填写核销说明。
CREATE TABLE IF NOT EXISTS `zz_shop_order_latepay` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'ID',
  `order_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '原订单ID',
  `trade_no` char(18) NOT NULL DEFAULT '' COMMENT '原订单号快照',
  `user_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '买家会员ID：0游客',
  `origin_status` tinyint(1) NOT NULL DEFAULT '0' COMMENT '发现时订单状态：1已支付，2已发货，3已关闭，4待确认退款，5已退款',
  `pay_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '原支付方式ID（对账与退款沿用原渠道）',
  `pay_name` varchar(32) NOT NULL DEFAULT '' COMMENT '支付方式名称快照',
  `order_amount` decimal(10,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '订单应付金额（商品金额+手续费）',
  `notify_amount` decimal(10,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '网关回调成功金额',
  `pay_trade_no` varchar(64) NOT NULL DEFAULT '' COMMENT '网关平台支付流水号',
  `notify_time` bigint NOT NULL DEFAULT '0' COMMENT '回调到达时间（秒）',
  `status` tinyint(1) NOT NULL DEFAULT '0' COMMENT '对账状态：0待处理，1已原路退款，2已核销无需退款',
  `refund_no` varchar(64) DEFAULT NULL COMMENT '平台退款流水号：未退款时为空',
  `admin_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '处理管理员ID',
  `handled_at` bigint NOT NULL DEFAULT '0' COMMENT '处理时间（秒）',
  `note` varchar(200) NOT NULL DEFAULT '' COMMENT '处理说明',
  `create_time` bigint NOT NULL DEFAULT '0' COMMENT '创建时间（秒）',
  `update_time` bigint NOT NULL DEFAULT '0' COMMENT '更新时间（秒）',
  PRIMARY KEY (`id`),
  -- (订单, 渠道, 平台支付流水) 唯一：同一订单同一渠道的同一笔到账只登记一次。
  UNIQUE KEY `uk_order_pay_trade` (`order_id`,`pay_id`,`pay_trade_no`),
  -- 平台退款流水按渠道内全局唯一，与 zz_shop_order_refund.uk_gateway_refund 口径一致；
  -- NULL 不参与唯一判定，未退款记录不冲突。
  UNIQUE KEY `uk_pay_refund_no` (`pay_id`,`refund_no`),
  KEY `idx_status_create` (`status`,`create_time`),
  KEY `idx_trade_no` (`trade_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='店铺迟到支付对账';

-- ----------------------------------------------------------------------
-- 32. 推广佣金冲销：订单实退完成（余额立即、平台退款确认时）按原佣金流水与金额幂等冲销。
-- 余额不足不扣成负数，也不回滚已发生的外部退款，而是挂账（status=0）供后台重试或人工核销；
-- 凭证异常（缺流水/多笔流水）只登记待人工审计，不自动扣款。一单最多一条记录。
CREATE TABLE IF NOT EXISTS `zz_shop_commission_reversal` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'ID',
  `order_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '原订单ID',
  `trade_no` char(18) NOT NULL DEFAULT '' COMMENT '订单号快照',
  `buyer_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '买家会员ID',
  `parent_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '佣金收款会员ID（原佣金流水所属会员）',
  `bill_id` bigint UNSIGNED NOT NULL DEFAULT '0' COMMENT '原佣金流水ID：0表示凭证待人工审计',
  `amount` decimal(14,2) UNSIGNED NOT NULL DEFAULT '0.00' COMMENT '应冲销佣金金额（原流水金额）',
  `source` tinyint(1) NOT NULL DEFAULT '0' COMMENT '触发点：0余额退款立即冲销，1平台退款确认时冲销',
  `status` tinyint(1) NOT NULL DEFAULT '0' COMMENT '冲销状态：0待追偿或待人工审计，1已冲销，2人工核销',
  `admin_id` int(11) UNSIGNED NOT NULL DEFAULT '0' COMMENT '最后处理管理员ID：0系统自动',
  `handled_at` bigint NOT NULL DEFAULT '0' COMMENT '处理时间（秒）',
  `note` varchar(200) NOT NULL DEFAULT '' COMMENT '处理说明',
  `create_time` bigint NOT NULL DEFAULT '0' COMMENT '创建时间（秒）',
  `update_time` bigint NOT NULL DEFAULT '0' COMMENT '更新时间（秒）',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_order_id` (`order_id`),
  KEY `idx_parent_status` (`parent_id`,`status`),
  KEY `idx_status_create` (`status`,`create_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='店铺推广佣金冲销';

-- 注册迟到支付与佣金冲销权限节点，使用自动分配 ID，不占用现有自定义节点。
-- 授权必须逐个节点单独 UPDATE：MySQL 多表 UPDATE 对同一角色行只更新一次，
-- JOIN 六个节点时只会带上其中任意一个 ID，其余节点会静默漏授权。
INSERT INTO `zz_system_node` (`node`,`title`,`type`,`is_auth`,`create_time`,`update_time`)
SELECT t.node, t.title, 2, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP() FROM (
    SELECT 'shop.order/latepay' AS node, '迟到支付对账' AS title
    UNION ALL SELECT 'shop.order/latepayconfirm', '确认迟到支付已退款'
    UNION ALL SELECT 'shop.order/latepaywriteoff', '核销迟到支付'
    UNION ALL SELECT 'shop.order/commissionreversal', '佣金冲销'
    UNION ALL SELECT 'shop.order/commissionreversalretry', '重试佣金冲销'
    UNION ALL SELECT 'shop.order/commissionreversalwriteoff', '人工核销佣金'
) t
WHERE NOT EXISTS (SELECT 1 FROM `zz_system_node` n WHERE n.node = t.node);
UPDATE `zz_system_role` r JOIN `zz_system_node` n ON n.node = 'shop.order/latepay'
SET r.auth = CONCAT_WS(',', NULLIF(r.auth, ''), n.id)
WHERE r.id = 1 AND NOT FIND_IN_SET(n.id, COALESCE(r.auth, ''));
UPDATE `zz_system_role` r JOIN `zz_system_node` n ON n.node = 'shop.order/latepayconfirm'
SET r.auth = CONCAT_WS(',', NULLIF(r.auth, ''), n.id)
WHERE r.id = 1 AND NOT FIND_IN_SET(n.id, COALESCE(r.auth, ''));
UPDATE `zz_system_role` r JOIN `zz_system_node` n ON n.node = 'shop.order/latepaywriteoff'
SET r.auth = CONCAT_WS(',', NULLIF(r.auth, ''), n.id)
WHERE r.id = 1 AND NOT FIND_IN_SET(n.id, COALESCE(r.auth, ''));
UPDATE `zz_system_role` r JOIN `zz_system_node` n ON n.node = 'shop.order/commissionreversal'
SET r.auth = CONCAT_WS(',', NULLIF(r.auth, ''), n.id)
WHERE r.id = 1 AND NOT FIND_IN_SET(n.id, COALESCE(r.auth, ''));
UPDATE `zz_system_role` r JOIN `zz_system_node` n ON n.node = 'shop.order/commissionreversalretry'
SET r.auth = CONCAT_WS(',', NULLIF(r.auth, ''), n.id)
WHERE r.id = 1 AND NOT FIND_IN_SET(n.id, COALESCE(r.auth, ''));
UPDATE `zz_system_role` r JOIN `zz_system_node` n ON n.node = 'shop.order/commissionreversalwriteoff'
SET r.auth = CONCAT_WS(',', NULLIF(r.auth, ''), n.id)
WHERE r.id = 1 AND NOT FIND_IN_SET(n.id, COALESCE(r.auth, ''));
