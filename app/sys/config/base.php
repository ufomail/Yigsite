<?php
return array (
  'site_title' => '艺个站',
  'site_logo' => '/admin/img/logo.png',
  'keyword' => 'aasd',
  'description' => 'asdfasdfasdf
asdfasdfasdfaasdfasdfasdf',
  'copyright' => 'Copyright © 2026 All Rights Reserved',
  // 旧版默认背景 denglu.jpg 已不在包内（2026-12-16 清理）；留空由皮肤/管理员配置决定
  'background' => '',
  'captcha_master' => env('APP.CAPTCHA_MASTER', ''),
  // 部署形态（IT-20261122-01-P1）：dev=开发全能力 / ops=客户运维 / readonly=只读。
  // 交付客户时按部署方式改成 ops 或 readonly；默认 dev 保持开发体验不变。
  'sys_mode' => 'dev',
);
