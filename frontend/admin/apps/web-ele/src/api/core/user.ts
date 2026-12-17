import type { UserInfo } from '@vben/types';

import { requestClient } from '#/api/request';

import { rsaEncryptField, rsaReady } from '#/utils/encrypt';

/**
 * 获取当前登录用户信息（含个人资料与权限上下文字段）
 */
export async function getUserInfoApi() {
  return requestClient.get<UserInfo>('/auth/me');
}

/**
 * 修改个人资料（头像/手机号/邮箱；head_img为通用相对路径，非敏感字段明文提交）
 */
export async function saveProfileApi(data: {
  email: string;
  head_img: string;
  phone: string;
}) {
  return requestClient.post('/system.user/info', data);
}

/**
 * 修改密码：三个密码字段RSA加密后提交（与登录同策略，明文不出前端）；
 * 成功后服务端吊销全部旧会话，前端须引导重新登录
 */
export async function changePasswordApi(data: {
  new_password: string;
  old_password: string;
  password_again: string;
}) {
  if (!rsaReady()) {
    throw new Error('加密组件未就绪，请刷新页面后重试');
  }
  const old_password = rsaEncryptField(data.old_password);
  const new_password = rsaEncryptField(data.new_password);
  const password_again = rsaEncryptField(data.password_again);
  if (!old_password || !new_password || !password_again) {
    throw new Error('加密组件未就绪，请刷新页面后重试');
  }
  return requestClient.post('/system.user/password', {
    password: new_password,
    old_password,
    password_again,
  });
}
