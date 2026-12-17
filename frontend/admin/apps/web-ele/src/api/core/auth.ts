import { reactive } from 'vue';

import { baseRequestClient, requestClient } from '#/api/request';
import { $t } from '#/locales';

import { rsaEncryptField, rsaReady, setRsaPublicKey } from '#/utils/encrypt';

export namespace AuthApi {
  /** 登录接口参数（明文，经rsaEncryptField加密后提交） */
  export interface LoginParams {
    captcha?: string;
    keep_login?: boolean;
    password?: string;
    username?: string;
  }

  /** 登录接口返回值（accessToken + 用户信息） */
  export interface LoginResult {
    accessToken: string;
    [key: string]: any;
  }

  export interface RefreshTokenResult {
    data: string;
    status: number;
  }

  /** 登录页配置（验证码开关 + RSA公钥） */
  export interface ConfigResult {
    captcha_enabled: boolean;
    rsa_public: string;
    site_title: string;
    logo_title: string;
    logo_image: string;
    favicon: string;
  }
}

// 品牌信息只保存在当前页面内存，不写入持久化偏好。
export const siteBrand = reactive({ favicon: '', logoImage: '', logoTitle: '', siteTitle: '' });
let latestBrandRequest = 0;
let appliedBrandRequest = 0;

/** 复用登录配置同步品牌信息和 RSA 公钥，避免较早发出的请求覆盖新设置。 */
export async function getAuthConfigApi() {
  const requestId = ++latestBrandRequest;
  const data = await requestClient.get<AuthApi.ConfigResult>('/auth/config');
  if (requestId > appliedBrandRequest) {
    appliedBrandRequest = requestId;
    setRsaPublicKey(data.rsa_public);
    Object.assign(siteBrand, {
      favicon: data.favicon || '',
      logoImage: data.logo_image || '',
      logoTitle: data.logo_title || '',
      siteTitle: data.site_title || '',
    });
  }
  return data;
}

/**
 * 登录：用户名与密码RSA加密后提交，明文不出前端（服务端仅收密文，fail closed）
 */
export async function loginApi(data: AuthApi.LoginParams) {
  if (!rsaReady()) {
    // 公钥未就绪（配置接口未返回/密钥不可用）：不提交，由调用方提示刷新
    throw new Error($t('custom.encryptionNotReady'));
  }
  const username = rsaEncryptField(data.username ?? '');
  const password = rsaEncryptField(data.password ?? '');
  if (!username || !password) {
    throw new Error($t('custom.encryptionNotReady'));
  }
  return requestClient.post<AuthApi.LoginResult>('/auth/login', {
    captcha: data.captcha,
    keep_login: data.keep_login ? 1 : 0,
    password,
    username,
  });
}

/**
 * 刷新accessToken：走登录时下发的cookie会话（withCredentials），响应体即新token字符串；
 * HTTP 401 表示cookie会话失效，前端走重新登录
 */
export async function refreshTokenApi() {
  return baseRequestClient.post<AuthApi.RefreshTokenResult>(
    '/auth/refresh',
    undefined,
    {
      withCredentials: true,
    },
  );
}

/**
 * 退出登录：服务端吊销当前token（Bearer携带）
 */
export async function logoutApi() {
  return requestClient.post('/auth/logout');
}

/**
 * 获取用户权限码（节点串集合，按钮级权限用）
 */
export async function getAccessCodesApi() {
  return requestClient.get<string[]>('/auth/codes');
}

/**
 * 系统公告：启用的公告前10条，内容为纯文本，不参与个人收件箱已读状态
 */
export async function getNoticesApi() {
  return requestClient.get<
    { content: string; date: string; id: number; isRead: boolean; title: string }[]
  >('/auth/notices');
}
