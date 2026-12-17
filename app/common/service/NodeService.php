<?php

namespace app\common\service;

use app\common\model\SystemNode;
use app\common\model\SystemRole;

class NodeService
{
    /**
     * 节点更新
     * @param $force 1为强制更新节点
     * @return bool|string
     */
    public static function refreshNode($force = 0)
    {
        try {
            $nodeList = (new NodeScanner(base_path() . 'adminapi' . DIRECTORY_SEPARATOR . 'controller', 'app\\adminapi\\controller'))->getNodelist();
        } catch (\Throwable $e) {
            trace('权限节点扫描失败：' . $e->getMessage(), 'error');
            return '节点扫描失败，请检查控制器注解';
        }
        if (empty($nodeList)) {
            add_log('节点更新失败，原因：暂无需要更新的系统节点');
            return '暂无需要更新的系统节点';
        }
        try {
            if ($force == 1) {
                $updateNodeList = SystemNode::whereIn('node', array_column($nodeList, 'node'))->select();
                $formatNodeList = array_format_key($nodeList, 'node');
                foreach ($updateNodeList as $vo) {
                    isset($formatNodeList[$vo['node']]) && SystemNode::where('id', $vo['id'])->update([
                        // 鉴权状态可能由管理员调整，强刷只同步标题，不能覆盖既存授权语义。
                        'title' => $formatNodeList[$vo['node']]['title'],
                    ]);
                }
            }
            $existNodeList = SystemNode::field('node,title,type,is_auth')->select();
            foreach ($nodeList as $key => $vo) {
                foreach ($existNodeList as $v) {
                    if ($vo['node'] == $v->node) {
                        unset($nodeList[$key]);
                        break;
                    }
                }
            }
            (new SystemNode)->saveAll($nodeList);
        } catch (\Exception $e) {
            if ($force == 0) {
                add_log('节点更新失败');
            } else {
                add_log('强制更新节点失败');
            }
            return '节点更新失败';
        }
        cache('zz_auth', null);
        $roleList = SystemRole::select()->toArray();
        foreach ($roleList as $v) {
            cache('zz_auth_node_list_' . $v['id'], null);
        }
        if ($force == 0) {
            add_log('节点更新成功');
        } else {
            add_log('强制更新节点成功');
        }
        return true;
    }

    /**
     * 清除失效节点
     * @return bool|string
     */
    public static function clearNode()
    {
        // TODO 检查角色、部门、岗位引用并提供删除预览后再恢复清理。
        return '当前版本暂不支持安全清除失效节点';
    }

    /**
     * 获取节点列表
     * @return array
     */
    public static function getNodeTreeList()
    {
        $list = SystemNode::select()->toArray();
        $list = self::buildNodeTree($list);
        return $list;
    }

    /**
     * 递归获取节点列表
     * @param array 节点数组
     * @return array
     */
    protected static function buildNodeTree($list)
    {
        $newList = [];
        $repeatString = "&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;";
        foreach ($list as $vo) {
            if ($vo['type'] == 1) {
                $newList[] = $vo;
                foreach ($list as $v) {
                    if ($v['type'] == 2 && strpos($v['node'], $vo['node'] . '/') !== false) {
                        $v['node'] = "{$repeatString}├{$repeatString}" . $v['node'];
                        $newList[] = $v;
                    }
                }
            }
        }
        return $newList;
    }
}
