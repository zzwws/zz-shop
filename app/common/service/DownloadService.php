<?php

namespace app\common\service;

use app\common\model\SystemDownload;

class DownloadService
{
    /**
     * 添加下载内容
     * @param string $title 下载内容标题
     * @param string $task 任务名或完整的任务类名
     * @param array $data 传到任务里的参数
     * @param int $id 指定下载内容ID，用来分批下载
     * @return int|string int为下载内容ID，string为错误信息
     */
    public static function add($title,$task,$data = [],$id = 0)
    {
        if(!$id){
            $res = SystemDownload::create(['uid' => request()->userInfo['id'],'title' => $title,'status' => 0,'url' => '','msg' => '','create_time' => time(),'update_time' => time()]);
            if(!$res){
                return '添加下载内容失败';
            }
            $id = $res->id;
        }else{
            $res = SystemDownload::field('id')->where('id',$id)->find();
            if(!$res){
                return '获取下载内容失败';
            }
        }
        $data += ['id' => $id,'title' => $title];
        try {
            \think\facade\Queue::push($task, $data);
        } catch (\Throwable $th) {
            return $th->getMessage();
        }
        return $id;
    }

    /**
     * 修改下载内容
     * @param int $id 需要修改数据的id
     * @param int $status 导出状态，0为等待导出，1为导出成功，2为导出失败，3为正在导出
     * @param string msg 错误信息
     * @param string $url 下载地址
     * @return bool
     */
    public static function save($id,$status,$msg = '',$url = '')
    {
        $data['status'] = $status;
        if($msg){
            $data['msg'] = $msg;
        }
        if($url){
            $data['url'] = $url;
        }
        $res = SystemDownload::where('id',$id)->save($data);
        if($res){
            return true;
        }else{
            return false;
        }
    }

    /**
     * 删除下载内容并且删除文件
     * @param int $id 需要删除数据的id
     * @return bool
     */
    public static function del($id)
    {
        $row = SystemDownload::field('url')->where('id',$id)->find();
        if($row){
            $path = public_path().$row['url'];
            if(is_file($path)){
                unlink($path);
            }
            $row->delete();
            return true;
        }else{
            return false;
        }
    }
}