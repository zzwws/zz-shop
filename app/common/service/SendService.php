<?php

namespace app\common\service;

use PHPMailer\PHPMailer\PHPMailer;
use AlibabaCloud\Client\AlibabaCloud;

class SendService
{
    /**
     * 发送邮件
     * @param string|array $to 收件人邮箱
     * @param string $title 邮件主题
     * @param string $content 邮件内容
     * @return bool
     */
    public static function mail($to, $title, $content)
    {
        if (get_setting('e_status') == 0) {
            return '未开启发送邮件';
        }

        $mail = new PHPMailer();

        $mail->isSMTP(); // 使用SMTP服务
        $mail->CharSet = get_setting('e_char_set'); // 编码格式为utf8，不设置编码的话，中文会出现乱码
        $mail->Host = get_setting('e_host'); // 发送方的SMTP服务器地址
        $mail->SMTPAuth = true; // 是否使用身份验证
        $mail->FromName = get_setting('e_from_name'); //设置发件人姓名（昵称） 任意内容，显示在收件人邮件的发件人邮箱地址前的发件人姓名
        $mail->Username = get_setting('e_username'); // 发送方的163邮箱用户名，就是你申请163的SMTP服务使用的163邮箱 
        $mail->Password = get_setting('e_password'); // 发送方的邮箱密码，注意用163邮箱这里填写的是“客户端授权密码”而不是邮箱的登录密码！ 
        $mail->SMTPSecure = get_setting('e_smtp_secure'); // 使用ssl协议方式 
        $mail->Port = get_setting('e_port'); // 163邮箱的ssl协议方式端口号是465/994

        $mail->setFrom(get_setting('e_set_from')); // 设置发件人信息，如邮件格式说明中的发件人，这里会显示为Mailer(xxxx@163.com），Mailer是当做名字显示
        if (is_array($to)) {
            foreach ($to as $v) {
                $mail->addAddress($v);
            }
        } else {
            $mail->addAddress($to); // 设置收件人信息，如邮件格式说明中的收件人，这里会显示为Liang(yyyy@163.com)
        }
        //$mail->addReplyTo("xxx@163.com");// 设置回复人信息，指的是收件人收到邮件后，如果要回复，回复邮件将发送到的邮箱地址
        //$mail->addCC("xxx@163.com");// 设置邮件抄送人，可以只写地址，上述的设置也可以只写地址(这个人也能收到邮件)
        //$mail->addBCC("xxx@163.com");// 设置秘密抄送人(这个人也能收到邮件)
        //$mail->addAttachment("bug0.jpg");// 添加附件


        $mail->Subject = $title; // 邮件标题
        // 正文按HTML发送：发货通知等模板含<p>/<pre>标签，缺省text/plain会把标签原样展示给收件人
        $mail->isHTML(true);
        $mail->Body = $content; // 邮件正文
        //$mail->AltBody = "This is the plain text纯文本";// 这个是设置纯文本方式显示的正文内容，如果不支持Html方式，就会用到这个，基本无用

        if (!$mail->send()) { // 发送邮件
            return $mail->ErrorInfo;
        } else {
            return true;
        }
    }

    /**
     * 发送短信
     * @param string $phone 手机号
     * @param string $code 模板CODE
     * @param array $param 模板变量值
     * @return bool|string
     */
    public static function sms($phone, $code, $param = [])
    {
        if (get_setting('sms_status') == 0) {
            return '未开启发送短信';
        }
        if (!preg_match("/^(?:(?:\+|00)86)?1[3-9]\d{9}$/", $phone)) {
            return '手机号格式不正确';
        }
        $AccessKeyId = get_setting('ali_AccessKeyId');
        $Secret = get_setting('ali_Secret');
        $sign = get_setting('ali_sign');
        return self::aliSms($AccessKeyId, $Secret, ['phone' => $phone, 'sign' => $sign, 'code' => $code, 'param' => $param ? json_encode($param) : '']);
    }

    /**
     * 阿里云短信服务
     * @param $AccessKeyId
     * @param $Secret
     * @param $params
     * @return bool
     * @throws ClientException
     */
    protected static function aliSms($AccessKeyId, $Secret, $params)
    {
        if (empty($params['phone'])) {
            return false;
        }
        // 创建客户端
        AlibabaCloud::accessKeyClient($AccessKeyId, $Secret)
            ->regionId('cn-hangzhou')
            ->asDefaultClient();
        try {
            $query = [
                'RigionId'     => 'cn_hangzhou',
                'PhoneNumbers' => $params['phone'],    // 输入的手机号
                'SignName'     => $params['sign'],    // 签名信息
                'TemplateCode' => $params['code'],    // 短信模板id  
            ];
            if (!empty($params['param'])) {
                $query['TemplateParam'] = $params['param'];
            }
            $result = AlibabaCloud::rpc()
                ->product('Dysmsapi')
                ->version('2017-05-25')
                ->action('SendSms')
                ->host('dysmsapi.aliyuncs.com')
                ->options([
                    // 这里的参数可以在openAPI Explorer里面查看
                    'query' => $query
                ])
                ->request();
            $arr = $result->toArray();
            // print_r($arr);
            if ($arr['Code'] == 'OK') {
                return true;
            } else {
                return $arr['Message'];
            }
        } catch (ClientException $e) {
            return $e->getErrorMessage();
        } catch (ServerException $e) {
            return $e->getErrorMessage();
        }
    }
}
