<?php

namespace app\common\command;

use app\common\service\RsaService;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * RSA密钥对生成命令：php think rsa:gen
 *
 * 主职责是RsaService生成兜底的子进程入口——Windows等未设置OPENSSL_CONF环境变量的进程里
 * openssl_pkey_new无法成功（openssl扩展初始化时固化了配置路径，进程内putenv无效），
 * 由RsaService以proc_open注入OPENSSL_CONF环境拉起本命令完成生成（子进程初始化时读到
 * 环境变量，keygen必然成功）。也可手动执行：Windows下需先设置环境变量再运行，
 * 如 set OPENSSL_CONF=D:\www\xx\config\security\openssl.cnf && php think rsa:gen
 */
class RsaGen extends Command
{
    protected function configure()
    {
        // 指令配置
        $this->setName('rsa:gen')->setDescription('生成登录传输加密的RSA密钥对（config/security/rsa_login_private.pem与rsa_login_public.pem）');
    }

    protected function execute(Input $input, Output $output)
    {
        // 密钥生成选项统一取自RsaService::keyOptions，避免位数等参数双处维护漂移
        $key = openssl_pkey_new(RsaService::keyOptions());
        if ($key === false) {
            // 环境缺OPENSSL_CONF时的典型报错（configuration file routines::no such file），附处理提示
            $output->writeln('密钥生成失败：' . (openssl_error_string() ?: '未知错误'));
            $output->writeln('提示：Windows下请先设置环境变量OPENSSL_CONF指向项目config/security/openssl.cnf再执行');
            return 1;
        }
        if (!RsaService::saveKeyPair($key)) {
            $output->writeln('密钥写盘失败：请检查config/security目录写权限');
            return 1;
        }
        // OK为RsaService子进程兜底约定的成功标记
        $output->writeln('OK');
        return 0;
    }
}
