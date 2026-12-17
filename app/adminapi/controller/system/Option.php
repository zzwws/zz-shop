<?php

namespace app\adminapi\controller\system;

use app\common\annotation\ControllerAnnotation;
use app\common\constants\AdminConstant;
use app\common\model\SystemDept;
use app\common\model\SystemPost;
use app\common\model\SystemRole;
use app\common\model\SystemUser;
use app\common\controller\CommonController;

/**
 * @ControllerAnnotation(title="通用下拉选项")
 *
 * 后台搜索下拉（xm-select 远程分页）统一数据源，沿用旧后台的响应结构和数据权限。
 * 不标注 @NodeAnotation：本控制器入口在 adminapi.php 的 no_auth_controller 白名单中，
 * 登录后所有角色可用。返回的仅是 id+名称选项，与各表单页原先服务端渲染进 HTML
 * 的内容一致，不新增敏感数据暴露面；若未来加入敏感选项类型，应改回节点授权方式。
 */
class Option extends CommonController
{
	/**
	 * 每页条数上限：防止 limit 传大值变相绕过分页全量拉取
	 */
	const LIMIT_MAX = 50;

	/**
	 * 选项查询统一入口（GET）
	 * 参数：type 选项类型 admin|role|dept|post（必填）
	 *      keyword 关键字（按名称/用户名模糊匹配）
	 *      page / limit 分页（limit 默认10，上限50）
	 *      include 需要回显的id集合（逗号分隔，编辑页跨页回显时服务端并入首页返回）
	 *      scope=1 管理员选项按上级账号候选口径过滤（仅超管开放全部启用账号，见adminOptions）
	 *      exclude_id 排除的id（pid/dept编辑时排除自己，防止自引用）
	 *      dept_id 岗位选项按部门过滤（部门-岗位联动）
	 *      pid_mode=1 部门选项按上级部门口径（首项"顶级部门"，含分支剪除）
	 */
	public function index()
	{
		$type    = input('get.type', '');
		$keyword = trim((string) input('get.keyword', ''));
		$page    = max(1, intval(input('get.page', 1)));
		$limit   = min(self::LIMIT_MAX, max(1, intval(input('get.limit', 10))));
		$include = array_filter(array_map('intval', explode(',', (string) input('get.include', ''))));

		switch ($type) {
			case 'admin':
				[$list, $total] = $this->adminOptions($keyword, $page, $limit);
				break;
			case 'role':
				[$list, $total] = $this->roleOptions($keyword, $page, $limit);
				break;
			case 'dept':
				[$list, $total] = $this->deptOptions($keyword, $page, $limit);
				break;
			case 'post':
				[$list, $total] = $this->postOptions($keyword, $page, $limit);
				break;
			default:
				$this->fail('未知的选项类型');
		}

		// 编辑回显：已选项可能不在当前页，仅首页把缺失的已选记录并入，保证xm-select能显示名称
		if ($include && $page === 1) {
			$list = $this->mergeInclude($type, $list, $include);
		}

		return json([
			'code'  => 0,
			'msg'   => '',
			'count' => $total,
			'data'  => $list,
		]);
	}

	/**
	 * 管理员选项（上级账号/日志与上传的归属账号搜索）
	 * @param string $keyword 用户名关键字
	 * @param int $page 页码
	 * @param int $limit 每页条数
	 * @return array [选项列表, 总数]
	 */
	protected function adminOptions(string $keyword, int $page, int $limit): array
	{
		$where = [];
		if ($keyword !== '') {
			$where[] = ['username', 'like', '%' . $keyword . '%'];
		}
		if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE) {
			// 数据权限恒定生效：本接口在免权限白名单中（登录即可调），不按可见范围过滤时
			// 任意低权限账号可分页枚举全部管理员用户名与备注
			$where[] = ['id', 'in', (new SystemUser())->getScopeUids()];
		} else if (intval(input('get.scope', 0)) === 1) {
			// 与表单页原 getPidList 口径一致：超管的上级候选为全部启用账号
			$where[] = ['status', '=', 1];
			$excludeId = intval(input('get.exclude_id', 0));
			if ($excludeId) {
				$where[] = ['id', '<>', $excludeId];
			}
		}
		$total = SystemUser::where($where)->count();
		$rows  = SystemUser::field('id,username,remarks')
			->where($where)
			->order('id', 'asc')
			->page($page, $limit)
			->select()
			->toArray();
		return [array_map([$this, 'adminLabel'], $rows), $total];
	}

	/**
	 * 管理员选项文案：用户名 + 备注（与原上级账号下拉展示格式一致）
	 * @param array $row 管理员记录
	 * @return array xm-select选项结构
	 */
	protected function adminLabel(array $row): array
	{
		return [
			'value' => $row['id'],
			'name'  => $row['username'] . ($row['remarks'] !== '' ? '（' . $row['remarks'] . '）' : ''),
		];
	}

	/**
	 * 角色选项（全部角色，与原下拉口径一致，不按状态过滤）
	 * @param string $keyword 角色名关键字
	 * @param int $page 页码
	 * @param int $limit 每页条数
	 * @return array [选项列表, 总数]
	 */
	protected function roleOptions(string $keyword, int $page, int $limit): array
	{
		$where = [];
		if ($keyword !== '') {
			$where[] = ['name', 'like', '%' . $keyword . '%'];
		}
		$total = SystemRole::where($where)->count();
		$rows  = SystemRole::field('id,name')
			->where($where)
			->order('id', 'asc')
			->page($page, $limit)
			->select()
			->toArray();
		return [array_map(fn($v) => ['value' => $v['id'], 'name' => $v['name']], $rows), $total];
	}

	/**
	 * 部门选项：复用模型树序缩进列表，保持与原下拉相同的层级展示
	 * @param string $keyword 部门名关键字（过滤后保持树序）
	 * @param int $page 页码
	 * @param int $limit 每页条数
	 * @return array [选项列表, 总数]
	 */
	protected function deptOptions(string $keyword, int $page, int $limit): array
	{
		$model = new SystemDept();
		if (intval(input('get.pid_mode', 0)) === 1) {
			// 上级部门口径：首项"顶级部门"，编辑时剪掉自己分支
			$list = $model->getPidDeptList(intval(input('get.exclude_id', 0)));
		} else {
			$list = $model->getTreeDeptList();
		}
		$options = [];
		foreach ($list as $v) {
			$options[] = ['value' => $v['id'], 'name' => $v['name']];
		}
		if ($keyword !== '') {
			$options = array_values(array_filter($options, function ($v) use ($keyword) {
				return str_contains($v['name'], $keyword);
			}));
		}
		$total = count($options);
		return [array_slice($options, ($page - 1) * $limit, $limit), $total];
	}

	/**
	 * 岗位选项（启用岗位，可按部门过滤做联动；排序与原部门-岗位联动数据一致）
	 * @param string $keyword 岗位名关键字
	 * @param int $page 页码
	 * @param int $limit 每页条数
	 * @return array [选项列表, 总数]
	 */
	protected function postOptions(string $keyword, int $page, int $limit): array
	{
		$where = [['status', '=', 1]];
		$deptId = intval(input('get.dept_id', 0));
		if ($deptId) {
			$where[] = ['dept_id', '=', $deptId];
		}
		if ($keyword !== '') {
			$where[] = ['name', 'like', '%' . $keyword . '%'];
		}
		$total = SystemPost::where($where)->count();
		$rows  = SystemPost::field('id,name')
			->where($where)
			->order('dept_id', 'asc')
			->order('sort', 'asc')
			->order('id', 'asc')
			->page($page, $limit)
			->select()
			->toArray();
		return [array_map(fn($v) => ['value' => $v['id'], 'name' => $v['name']], $rows), $total];
	}

	/**
	 * 把当前页缺失的已选记录并入选项列表（编辑回显，跨页/被搜索过滤掉时仍能显示名称）
	 * @param string $type 选项类型
	 * @param array $list 当前页选项
	 * @param array $include 需要回显的id集合
	 * @return array 并入后的选项列表
	 */
	protected function mergeInclude(string $type, array $list, array $include): array
	{
		$missing = array_diff($include, array_column($list, 'value'));
		if (!$missing) {
			return $list;
		}
		$extra = [];
		switch ($type) {
			case 'admin':
				// 回显同主列表口径：非超管仅并入自身可见范围内的账号，include可按id遍历时同样受限
				$where = [['id', 'in', $missing]];
				if (request()->userInfo['role'] != AdminConstant::SUPER_ADMIN_ROLE) {
					$where[] = ['id', 'in', (new SystemUser())->getScopeUids()];
				}
				$rows = SystemUser::field('id,username,remarks')->where($where)->select()->toArray();
				$extra = array_map([$this, 'adminLabel'], $rows);
				break;
			case 'role':
				$rows = SystemRole::field('id,name')->where('id', 'in', $missing)->select()->toArray();
				$extra = array_map(fn($v) => ['value' => $v['id'], 'name' => $v['name']], $rows);
				break;
			case 'dept':
				// 部门名称带层级缩进，必须走树序列表取原始文案
				$rows = (new SystemDept())->getTreeDeptList();
				foreach ($rows as $v) {
					if (in_array($v['id'], $missing)) {
						$extra[] = ['value' => $v['id'], 'name' => $v['name']];
					}
				}
				break;
			case 'post':
				$rows = SystemPost::field('id,name')->where('id', 'in', $missing)->select()->toArray();
				$extra = array_map(fn($v) => ['value' => $v['id'], 'name' => $v['name']], $rows);
				break;
		}
		return array_merge($list, $extra);
	}
}
