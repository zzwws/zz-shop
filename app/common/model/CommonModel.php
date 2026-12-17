<?php

namespace app\common\model;

use app\common\constants\AdminConstant;
use think\Model;

/**
 * Class CommonModel
 * @package app\common\model
 */
class CommonModel extends Model
{
    /**
     * 自动时间戳类型
     */
    protected $autoWriteTimestamp = true;

    /**
     * 创建时间
     */
    protected $createTime = 'create_time';

    /**
     * 更新时间
     */
    protected $updateTime = 'update_time';

    /**
     * 软删除
     */
    // use \think\model\concern\SoftDelete;
    // protected $deleteTime = false;
    
    /**
     * 类型转换
     */
    protected $type = [// 以下字段数据表必须包含（ThinkPHP8使用，ThinkPHP6要去掉）
        'create_time'    =>  'int',
        'update_time'     =>  'int',
    ];
    
    /**
     * 指定角色获取管理员添加的数据
     */
    public $pageRole = [];

    /**
     * 获取数据列表
     * @param array $param 请求参数
     * @param array $where where条件
     * @param string $alias 当前数据表的别名
     * @param array $join 联表查询
     * @param array $additional 附加链式操作，支持多个
     * @param bool $export 是否为导出数据
     * @param int $maxLimit 最大limit限制
     * @return array
     */
    public function buildTableParames($param, $where = [], $alias = '', $join = [], $additional = [], $export = false, $maxLimit = 100)
    {
        // 区分用户数据
        // $controller = request()->controller();
        // if (request()->userInfo['role'] === AdminConstant::SUPER_ADMIN_ROLE) {
        //     if (!empty($param['search']['uid'])) {
        //         $where[] = ['uid', '=', $param['search']['uid']];
        //     }
        // } else if (request()->userInfo['role'] !== AdminConstant::SUPER_ADMIN_ROLE || empty($param['search']['uid']) && stripos($controller,'system') === false) {
        //     $where[] = ['uid', '=', request()->userInfo['id']];
        // }

        $param['limit'] = !empty($param['limit']) ? $param['limit'] : 20;
        if ($param['limit'] > $maxLimit) {
            $param['limit'] = $maxLimit;
        }
        $param['page'] = !empty($param['page']) ? $param['page'] : 1;
        $limit_offset = ($param['page'] - 1) * $param['limit'];
        // 排序字段白名单（仅字母数字下划线点，防order表达式异常与注入面）、排序方向仅asc/desc
        $param['sortField'] = (!empty($param['sortField']) && preg_match('/^[a-zA-Z_][a-zA-Z0-9_.]*$/', $param['sortField'])) ? $param['sortField'] : ($alias ? $alias . '.id' : 'id');
        $param['sortType'] = strtolower($param['sortType'] ?? '') === 'asc' ? 'asc' : 'desc';
        $res = $this->where($where);
        if ($alias) {
            $res->alias($alias);
        }
        if ($join) {
            $type = !empty($join[2]) ? $join[2] : 'INNER';
            $res->join($join[0], $join[1], $type);
        }
        if ($additional) {
            if (is_array($additional[0])) {
                foreach ($additional as $v) {
                    if (!empty($v[3])) {
                        $res->{$v[0]}($v[1], $v[2], $v[3]);
                    } else if (!empty($v[2])) {
                        $res->{$v[0]}($v[1], $v[2]);
                    } else {
                        $res->{$v[0]}($v[1]);
                    }
                }
            } else {
                if (!empty($additional[3])) {
                    $res->{$additional[0]}($additional[1], $additional[2], $additional[3]);
                } else if (!empty($additional[2])) {
                    $res->{$additional[0]}($additional[1], $additional[2]);
                } else {
                    $res->{$additional[0]}($additional[1]);
                }
            }
        }

        $count = $res->count();
        $data['count'] = $count;
        $res = $res->order($param['sortField'], $param['sortType'])->limit($limit_offset, $param['limit']);
        if (!$export) {
            $rows = $res->select()->toArray();
            // foreach ($rows as &$v) {
                //     if (!empty($v['uid'])) {
                //         if (!empty($username[$v['uid']])) {
                //             $v['username'] = $username[$v['uid']];
                //         } else {
                //             $user = SystemUser::field('username,remarks')->where('id', $v['uid'])->find();
                //             $v['username'] = $user['username'].'（'.$user['remarks'].'）';
                //             $username[$v['uid']] = $v['username'];
                //         }
                //     }
            // }
        } else {
            $rows = [];
            foreach ($res->cursor() as $cursor) {
                $row = $cursor->toArray();
                $rows[] = $row;
            }
        }

        $data['data'] = $rows;
        return $data;
    }

    /**
     * 按数据权限范围获取可见的管理员ID集
     * 范围：1当前用户，2当前组员（自己+子账号），3当前部门（同部门成员；未选部门时退化为当前用户）
     * 仅非超管调用（超管不做数据隔离）
     * TODO 当前部门仅一层dept，如需包含子部门成员可按部门树扩展
     * @param array|null $user 指定账号（默认当前登录管理员）
     * @return array
     */
    public function getScopeUids($user = null)
    {
        $user = $user ?: request()->userInfo;
        // data_scope用??兜底：ALTER前的旧查询缓存行可能没有该键
        $scope = intval($user['data_scope'] ?? 2);
        if ($scope === 3 && !empty($user['dept'])) {
            $rows = SystemUser::field('id')->where('dept', '=', $user['dept'])->select();
            $ids = [];
            foreach ($rows as $v) {
                $ids[] = $v['id'];
            }
            return $ids;
        } else if ($scope === 2) {
            // 当前组员：自己+子账号（复用pid层级体系）
            return $this->getUserSon($user['id']);
        }
        return [$user['id']];
    }

    /**
     * 判断当前数据是否属于当前用户
     * @param array|int $id 当前数据id
     * @return int
     */
    public function currentData($id = '')
    {
        $uid = [];
        if (!$id) {
            $id = input('id');
        }
        if (request()->userInfo['role'] !== AdminConstant::SUPER_ADMIN_ROLE) {
            // 可见范围按管理员配置的数据权限计算（1当前用户 2自己+子账号 3同部门成员）
            $uid = $this->getScopeUids();
        }
        if ($uid && $id) {
            $rows = $this->field('uid')->where('id', 'in', $id)->select();
            foreach ($rows as $v) {
                if (!in_array($v->uid, $uid)) {
                    \app\common\support\ApiResponse::forbidden('当前数据不属于当前用户');
                }
            }
        }

        $uid = request()->userInfo['id'];
        if (request()->userInfo['role'] === AdminConstant::SUPER_ADMIN_ROLE) {
            $uid = input('uid');
        }
        return $uid;
    }

    /**
     * 获取指定字段（单个）的所有数据
     * @param string $name 指定字段（单个）
     * @param int|array $id ID
     * @return string
     */
    public function getFieldData($name, $id = '')
    {
        $arr = [];
        if (!$id) {
            $id = input('id');
        }
        $rows = $this->field($name)->where('id', 'in', $id)->select();
        foreach ($rows as $v) {
            if (!in_array($v[$name], $arr)) {
                $arr[] = $v[$name];
            }
        }
        return implode(',', $arr);
    }

    /**
     * 获取当前用户的所有子账号ID
     * @param int $uid 用户ID
     * @param bool $oneself 是否加入当前用户ID
     * @return array
     */
    public function getUserSon($uid = 0, $oneself = true)
    {
        $uid_arr = [];
        if (!$uid) {
            $uid = request()->userInfo['id'];
        }
        if ($oneself) {
            $uid_arr[] = $uid;
        }
        $rows = SystemUser::field('id')->where('pid', '=', $uid)->select();
        foreach ($rows as $v) {
            $uid_arr[] = $v['id'];
        }
        return $uid_arr;
    }

    /**
     * 获取当前用户的所有用户数据
     * @return array 
     */
    public function getUserData()
    {
        if (request()->userInfo['role'] == AdminConstant::SUPER_ADMIN_ROLE) {
            $user = SystemUser::field('id,username,remarks')->select()->toArray();
        } else {
            if (empty(request()->userInfo['pid'])) {
                $user = SystemUser::field('id,username,remarks')->where('id|pid', '=', request()->userInfo['id'])->select()->toArray();
            } else {
                $user = [];
            }
        }
        return $user;
    }

    /**
     * 获取用户where查询条件
     * @param bool $manager 是否加入上级和管理员
     * @param int $uid 指定用户ID
     * @return array 
     */
    public function getUserWhere($manager = false, $uid = 0)
    {
        $where = [];
        $user = request()->userInfo;
        if ($uid) {
            $user = SystemUser::cache(true)->find($uid);
        }
        if ($user['role'] !== 1) {
            if ($manager) {
                if (in_array($user['role'], $this->pageRole)) { // 指定角色获取管理员添加的数据
                    $uid[] = $user['id'];
                    $user = SystemUser::field('id')->where('role', '=', 1)->select();
                    foreach ($user as $v) {
                        $uid[] = $v['id'];
                    }
                } else if (!empty($user['pid'])) {
                    $uid = [$user['id'], $user['pid']];
                } else {
                    $uid = $this->getUserSon();
                }
                $where[] = ['uid', 'in', $uid];
            } else {
                // 按管理员配置的数据权限过滤：1当前用户 2当前组员(自己+子账号) 3当前部门(同部门成员)
                $where[] = ['uid', 'in', $this->getScopeUids($user)];
            }
        }
        return $where;
    }

    /**
     * 获取用户下拉框数据
     * @param string $field 指定获取字段
     * @param bool $field_name 指定字段加入用户名作为后缀
     * @param bool $manager 是否加入上级和管理员
     * @return array
     */
    public function getSelectData($field = '', $field_name = '', $manager = false)
    {
        $username_arr = [];
        $where = $this->getUserWhere($manager);
        if ($field_name && !in_array('uid', explode(',', $field))) {
            $field .= ',uid';
        }
        $data = $this->field($field)->where($where)->select()->toArray();
        if ($field_name) {
            foreach ($data as &$v) {
                if (!empty($username_arr[$v['uid']])) {
                    $username = $username_arr[$v['uid']];
                } else {
                    $username = SystemUser::where('id', $v['uid'])->value('username');
                    $username_arr[$v['uid']] = $username;
                }
                $v[$field_name] = $v[$field_name] . '（' . $username . '）';
            }
        }
        return $data;
    }
}
