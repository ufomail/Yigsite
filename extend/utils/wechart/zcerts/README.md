# 微信支付证书目录

> 放置 **微信支付 APIv3** 运行所需的密钥文件。私钥严禁入库（`.gitignore` 已排除 `*.pem`）。

## 需要哪些文件

| 文件 | 用途 | 是否必需 |
|---|---|---|
| `apiclient_key.pem` | 商户 API 私钥（下单签名） | 必需 |
| `public.pem` | 微信支付公钥（回调解密/验签） | 必需 |
| `apiclient_cert.pem` | 商户证书（仅用于取序列号，运行时不读） | 可选留档 |

## 对应配置（mp 应用 config，`php gtsys application edit <app_id> --config_file=...`）

```
wx_mch_id                   = 商户号
wx_serial_no                = 商户证书序列号（从 apiclient_cert.pem 取，去掉 0x 前缀）
wx_private_key_path         = extend/utils/wechart/zcerts/apiclient_key.pem
wx_v3_key                   = APIv3 密钥（32 位）
wx_platform_public_key_id   = PUB_KEY_ID_...（微信支付公钥 ID）
wx_platform_public_key_path = extend/utils/wechart/zcerts/public.pem
wx_notify_url               = https://<域名>/mp/Pay/notify
card_pay_mock               = 0
```

路径可写相对项目根的形式（`PaymentService::certPem()` 会用 `root_path()` 拼接），
这样本地 Windows 与线上 Linux 共用同一份配置。

## 部署

`git pull` **不会**覆盖本目录（`*.pem` 已被忽略）。换机器/新环境时手工拷贝一次：

```bash
mkdir -p extend/utils/wechart/zcerts
chown -R www:www extend/utils/wechart/zcerts
chmod 750 extend/utils/wechart/zcerts
chmod 600 extend/utils/wechart/zcerts/*.pem
```
