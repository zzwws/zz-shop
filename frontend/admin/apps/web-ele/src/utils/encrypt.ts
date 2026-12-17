import { JSEncrypt } from 'jsencrypt';

/**
 * RSA字段加密（登录/改密等敏感字段提交用），与后端RsaService约定同构：
 * 密文 = base64(RSA_PKCS1(JSON{d:字段明文, t:提交时刻秒级时间戳}))，
 * t由服务端校验时效，链路捕获的历史密文重放无效；公钥随 /auth/config 下发（公开无妨）
 */
let encryptor: null | JSEncrypt = null;
let rsaPublicKey = '';

/**
 * 设置RSA公钥（登录页加载时经 getAuthConfigApi 注入；空串表示服务端密钥不可用，
 * 后端拒收明文，提交前须以 rsaReady() 判定）
 * @param key PEM格式公钥
 */
export function setRsaPublicKey(key: string) {
  rsaPublicKey = key;
  // 换公钥必须重建实例：JSEncrypt内部缓存了setPublicKey的结果
  encryptor = null;
}

/**
 * 公钥是否已就绪（可加密）
 */
export function rsaReady(): boolean {
  return rsaPublicKey !== '';
}

/**
 * 加密单个字段
 * @param value 字段明文
 * @returns base64密文；公钥未就绪或加密失败返回null（调用方拦截提交并提示刷新重试）
 */
export function rsaEncryptField(value: string): null | string {
  if (!rsaPublicKey) {
    return null;
  }
  if (encryptor === null) {
    encryptor = new JSEncrypt();
    encryptor.setPublicKey(rsaPublicKey);
  }
  // jsencrypt加密失败返回false（公钥格式非法等），统一归一为null
  const encrypted = encryptor.encrypt(
    JSON.stringify({ d: value, t: Math.floor(Date.now() / 1000) }),
  );
  return encrypted === false ? null : encrypted;
}
