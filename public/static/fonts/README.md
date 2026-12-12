# 图片模板字体目录（`config/image.php` 的 `font_dir`）

把模板文字层要用的字体文件（`.ttf` / `.otf` / `.ttc`）**直接放本目录**即可，
`base\image\TemplateRepo::fonts()` 会自动列出，模板里用**文件名**引用（如 `simhei.ttf`）。

## 为什么字体不进仓库

字体体积大（中文字体常见 5~20MB）且授权各异（不少"免费商用"字体仍有分发限制），
所以本目录**默认只放这一份说明**：

- 开发/演示环境：主目录为空时，会自动兜底到 `config/image.php` 的 `font_fallback_dir`
  （默认指向 composer 依赖 `topthink/think-captcha` 自带的中文字体，开箱即可渲染中文）；
- 生产环境：请把自有字体放本目录，并把 `font_fallback_dir` 留空，避免依赖 vendor 内容。

## 安全约束（`TemplateRepo::fontPath()`）

- 只取 `basename`：`../../etc/passwd` 会被削成 `passwd`，**禁止目录穿越**；
- 扩展名必须在 `config/image.php` 的 `font_ext` 白名单内；
- 文件必须真实存在，否则**抛异常**（不静默回落默认字体 —— 那种行为会表现为"改了字体没效果"，
  极难排障，是 qipeima `ImageService.php:331-334` 的原坑）。
