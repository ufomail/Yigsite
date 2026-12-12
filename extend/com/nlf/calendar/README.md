# com/nlf/calendar（第三方农历库）

- 来源：https://github.com/6tail/lunar-php ，版本 **1.4.7**，许可 **MIT**。
- 为什么 vendor 到这里：Composer 镜像不可达（HTTP 567），项目 `extend/` 走 PSR-0，直接放源码即可加载。
- 用途：电子名片「日期 + 黄历」（`app/mp/service/CardAlmanacService.php`）——农历、干支、节气、节日、宜忌、冲煞。
- 升级方式：下载新版本 zip，覆盖 `src/*` 到本目录；跑 `php vendor/bin/phpunit --filter CardAlmanacTest`。
- 不要在本目录里改业务逻辑；业务口径一律写在 `CardAlmanacService`。
