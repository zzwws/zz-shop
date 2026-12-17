<?php
namespace app\common\model;


class SystemDept extends CommonModel
{
    /**
     * 获取树序缩进的部门全量列表（父在前子在后）
     * @param int $excludeId 需要剪掉的分支根ID（编辑上级部门时传当前部门，子孙一并剪掉防成环）
     * @return array
     */
    public function getTreeDeptList($excludeId = 0)
    {
        $list = $this->field('id,pid,name,auth,sort,status,remarks,create_time,update_time')->order('sort', 'asc')->order('id', 'asc')->select()->toArray();
        return $this->buildPidDept(0, $list, $excludeId);
    }

    /**
     * 获取上级部门下拉列表（树序缩进，首项为顶级部门）
     * @param int $excludeId 需要剪掉的分支根ID
     * @return array
     */
    public function getPidDeptList($excludeId = 0)
    {
        $pidDeptList = $this->buildPidDept(0, $this->field('id,pid,name,auth,sort,status,remarks,create_time,update_time')->order('sort', 'asc')->order('id', 'asc')->select()->toArray(), $excludeId);
        $pidDeptList = array_merge([[
            'id'   => 0,
            'pid'  => 0,
            'name' => '顶级部门',
        ]], $pidDeptList);
        return $pidDeptList;
    }

    /**
     * 递归构建树序缩进列表（name 按层级加全角空格缩进，layui 表格会转义HTML故不用&nbsp;）
     * @param int $pid 父部门ID
     * @param array $list 部门数据
     * @param int $excludeId 需要剪掉的分支根ID
     * @param int $level 层级
     * @return array
     */
    protected function buildPidDept($pid, $list, $excludeId = 0, $level = 0)
    {
        $newList = [];
        foreach ($list as $vo) {
            if ($vo['pid'] == $pid) {
                // 剪掉指定分支：当前部门被排除后其子孙因父节点缺失自然不会出现在结果里
                if ($excludeId && $vo['id'] == $excludeId) {
                    continue;
                }
                $vo['name'] = $level > 0 ? str_repeat('　', $level) . '├ ' . $vo['name'] : $vo['name'];
                $newList[] = $vo;
                $childList = $this->buildPidDept($vo['id'], $list, $excludeId, $level + 1);
                !empty($childList) && $newList = array_merge($newList, $childList);
            }
        }
        return $newList;
    }

    /**
     * 获取指定部门及其所有子孙部门ID（编辑上级部门时用于兜底校验防成环）
     * @param int $id 部门ID
     * @return array
     */
    public function getSonIds($id)
    {
        $ids = [$id];
        // 逐层向下收集子部门ID，直到没有新子部门（正常树必收敛）
        while (true) {
            $rows = $this->field('id')->where('pid', 'in', $ids)->select()->toArray();
            $childIds = array_unique(array_diff(array_map('intval', array_column($rows, 'id')), $ids));
            if (empty($childIds)) {
                break;
            }
            $ids = array_merge($ids, $childIds);
        }
        return $ids;
    }
}
