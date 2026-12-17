<?php

namespace app\common\service;

use app\common\model\SystemMenu;

class MenuService
{
	/**
	 * 清空全部菜单初始化缓存（角色+部门+岗位），菜单增删改后调用，保证各权限来源即时生效
	 * @return void
	 */
	public static function clearInitCache()
	{
		$rows = \app\common\model\SystemRole::field('id')->select();
		foreach ($rows as $v) {
			cache('zz_systemInit_' . $v->id, null);
		}
		$rows = \app\common\model\SystemDept::field('id')->select();
		foreach ($rows as $v) {
			cache('zz_systemInit_d' . $v->id, null);
		}
		// 岗位缓存key带部门段：d{dept_id}p{id}
		$rows = \app\common\model\SystemPost::field('id,dept_id')->select();
		foreach ($rows as $v) {
			cache('zz_systemInit_d' . $v->dept_id . 'p' . $v->id, null);
		}
	}

	/**
	 * 获取子菜单列表
	 * @return array
	 */
	public static function getPidMenuList()
	{
		$list = SystemMenu::field('id,pid,title')->where('status', '=', 1)->select()->toArray();
		$pidMenuList = self::buildPidMenu(0, $list);
		$pidMenuList = array_merge([[
			'id'    => 0,
			'pid'   => 0,
			'title' => '顶级菜单',
		]], $pidMenuList);
		return $pidMenuList;
	}

	/**
	 * 递归获取子菜单列表
	 * @return array
	 */
	protected static function buildPidMenu($pid, $list, $level = 0)
	{
		$newList = [];
		foreach ($list as $vo) {
			if ($vo['pid'] == $pid) {
				$level++;
				foreach ($newList as $v) {
					if ($vo['pid'] == $v['pid'] && isset($v['level'])) {
						$level = $v['level'];
						break;
					}
				}
				$vo['level'] = $level;
				if ($level > 1) {
					$repeatString = "&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;";
					$markString   = str_repeat("{$repeatString}├{$repeatString}", $level - 1);
					$vo['title']  = $markString . $vo['title'];
				}
				$newList[] = $vo;
				$childList = self::buildPidMenu($vo['id'], $list, $level);
				!empty($childList) && $newList = array_merge($newList, $childList);
			}
		}
		return $newList;
	}
}
