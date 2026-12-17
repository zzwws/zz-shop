<?php

namespace app\common\service;

/**
 * 登录防护校验异常：message为用户可见提示，各端控制器捕获后按自己的响应格式输出
 * （不继承think的HttpResponseException，避免在服务层耦合某一端的响应格式）
 */
class LoginGuardException extends \RuntimeException
{
}
