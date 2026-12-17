# 去 UI 味：把模板站调成「这个行业里真实存在的公司」

> 适用场景：客户说「看着像模板」「像 AI 做的」「太花哨」「不像我们行业」。
>
> 核心判断：**UI 味不是丑，是「不属于这个行业」**。一张手拉手的图库照片放在精密模具公司首页，
> 就是最强的"假"信号——比任何配色问题都致命。

---

## 1. 判据：先能指出味道从哪来

按下面六条打勾，命中三条以上就该动手术：

| 信号 | 具体表现 |
|---|---|
| 主色是紫 / 亮蓝 / 渐变 | `#5b5bd6`、`#7c3aed`、`linear-gradient(135deg,…)` |
| 到处是胶囊 | 按钮、标签、筛选、搜索框全是 `border-radius: 999px` |
| 大圆角 + 投影 | 卡片 `16/24px` 圆角 + 三层阴影 + hover 上浮 |
| 大留白空转 | 每个 section 上下 90~120px，一屏只放一句话 |
| 居中巨标题 | hero 居中、`clamp(40px…)`、副标题居中、两个按钮并排 |
| 图库摆拍图 | 握手、纸飞机、山顶张臂、地铁里看平板的人 |

一句话自检：**首屏 3 秒能不能说出「这家公司做什么、给谁做」**。说不出来就是 UI 味。

---

## 2. 先改令牌，再改组件（省 80% 的工作量）

Yigsite 主题所有组件都吃 tokens，**覆盖变量等于全站换肤**，比逐组件写 CSS 稳得多。

在站点 CSS 片段（`POST/PUT /sites/{site}/css`）里写：

```css
:root, .site-body{
  /* 主色：紫 → 行业色（制造业深蓝、医疗青、律所藏青、食品暖棕） */
  --color-brand:#12345c;
  --color-brand-strong:#0d2544;
  --color-brand-soft:#e9edf3;
  /* 中性化边框：主题边框常带主色紫调 */
  --color-text:#11161d;
  --color-text-muted:#5c6169;
  --color-border:#e2e5e9;
  /* 圆角归零：一次干掉所有胶囊与圆角 */
  --radius-sm:0; --radius-md:0; --radius-lg:0; --radius-pill:0;
  /* 阴影归零 */
  --shadow-xs:none; --shadow-sm:none; --shadow-md:none;
}
```

取值参考：

| 行业 | 主色 | 说明 |
|---|---|---|
| 制造业 / 机械 / 模具 | `#12345c` 深蓝 或 `#0f1720` 近黑 | 配红色 `#c8102e` 做强调（数据线、当前页） |
| 建筑 / 建材 | `#2f3e46` 石墨 | 强调用土黄 |
| 医疗 / 生物 | `#0f6f6c` 深青 | 少用红 |
| 律所 / 财税 | `#1c2b4a` 藏青 | 一切从简 |
| 食品 / 农业 | `#7a4b2a` 暖棕 | 配米白底 |

> **为什么先改这个**：改完令牌，筛选按钮、标签、卡片、输入框、分页会自动一起变。
> 只在最后补少量组件（如 `.site-filter__item.is-active`）即可。

---

## 3. 五个高频动作

### 3.1 首屏改成「全宽背景图 + 遮罩 + 叠加文字」

模板的默认 hero 是「文字在上、图片在下」或「左文右图」，都是 SaaS 形状。企业站要的是 banner。

```css
.site-body .site-hero--media{
  position:relative; padding:0 !important; overflow:hidden; background:#0b1118;
  /* 出血到视口宽：比改主题容器宽度安全 */
  margin-left:calc(50% - 50vw); margin-right:calc(50% - 50vw);
}
.site-body .site-hero--media > .site-container{
  position:relative; z-index:2; padding-top:92px; padding-bottom:92px;
  max-width:1170px; margin:0 auto;
}
.site-body .site-hero--media .site-hero__media{ position:absolute; inset:0; z-index:0; margin:0; height:100%; }
.site-body .site-hero--media .site-hero__media img{ width:100%; height:100%; object-fit:cover; border-radius:0; }
/* 左侧压暗，保证白字可读 */
.site-body .site-hero--media .site-hero__media::after{
  content:""; position:absolute; inset:0;
  background:linear-gradient(90deg,rgba(6,11,18,.9) 0%,rgba(6,11,18,.62) 52%,rgba(6,11,18,.22) 100%);
}
.site-body .site-hero--media .site-hero__eyebrow,
.site-body .site-hero--media .site-hero__title,
.site-body .site-hero--media .site-hero__desc,
.site-body .site-hero--media .site-hero__ctas{ position:relative; z-index:3; color:#fff; }
```

**eyebrow 必须去胶囊**（模板默认淡色底 + 999px + 主色字，白底白字会看不见）：

```css
.site-body .site-hero__eyebrow,
.site-body .site-section__eyebrow{
  background:transparent !important; border:0 !important; border-radius:0 !important;
  padding:0 !important; color:#8a8f99 !important;
  font-size:11.5px !important; letter-spacing:.16em; text-transform:uppercase;
}
```

### 3.2 标题左对齐（注意 flex 陷阱）

只压 `text-align` 常常无效——标题元素自身带 `text-align:center`，副标题在 flex 行里被推到右侧。

```css
.site-body .site-section [class*="__title"],
.site-body .site-section [class*="__subtitle"],
.site-body .site-section [class*="__eyebrow"]{ text-align:left !important; }

/* flex 子项必须占满一行才会换行 */
.site-body .site-section [class*="__subtitle"]{
  flex:0 0 100% !important; width:100% !important;
  margin:4px 0 0 0 !important; align-self:flex-start !important;
}
```

### 3.3 圆角与阴影

令牌归零后，仍有个别组件硬编码，补一刀：

```css
.site-body img,
.site-body [class*="__media"]{ border-radius:0 !important; }
.site-body .site-card{ box-shadow:none !important; }
.site-body .site-card:hover{ transform:none !important; box-shadow:none !important; }
```

**图片圆角常常在父容器上**（`overflow:hidden` + radius），只压 `img` 不够，要连 `[class*="__media"]` 一起压。

### 3.4 压留白（要压过主题变体）

`site-sections-airy` 这类变体的选择器权重比单类高，必须提高优先级：

```css
.site-body .site-section{ padding-top:40px !important; padding-bottom:40px !important; }
@media (max-width:768px){ .site-body .site-section{ padding-top:28px !important; padding-bottom:28px !important; } }
```

经验值：企业站 section 上下 36~48px；SaaS 落地页常见 88~120px。

### 3.5 顶栏 / 页脚深色

```css
.site-body .site-header{ background:#0f1720 !important; border-bottom:1px solid #1b2636; }
.site-body .site-nav__links a{ color:rgba(255,255,255,.85) !important; }
.site-body .site-nav__links a.is-active{ color:#fff !important; border-bottom:2px solid #c8102e; }
.site-body .site-footer{ background:#0f1720 !important; color:#b6bdc7; }
/* 顶栏搜索框别留白胶囊 */
.site-body .site-nav__search input{
  background:rgba(255,255,255,.08) !important; border:1px solid rgba(255,255,255,.22) !important;
  color:#fff !important; border-radius:0 !important;
}
```

---

## 4. 换图：比 CSS 更关键的一步

**先换图，再调样式**。图库摆拍图不换，CSS 调得再干净也像模板。

| 别用 | 用 |
|---|---|
| 一群人握手 / 叠手 | 厂区鸟瞰、车间全景、设备特写 |
| 山顶张臂 / 手指纸飞机 | 产品特写、产线、检测环节 |
| 地铁里看平板的商务人士 | 前台 / 品牌墙 / 团队工作照（真实场景） |
| 无意义抽象几何 | 行业相关实拍 |

做法：

1. 从参考站/客户素材里批量下载候选图；
2. **拼一张 contact sheet 一次挑完**（PHP GD 十几行，避免一张张看）；
3. 通过 `POST /upload/image?site=…` 上传到站内，用返回 URL，**不要 hotlink 原站**。

---

## 5. 各页面清单

| 页面 | 必查项 |
|---|---|
| 首页 | hero 是否全宽 banner；数据条是否像看板（竖线 + 大数字）；卡片是否直角；区块标题是否左对齐 |
| 内页（关于/产品） | 无图 hero 的渐变背景是否去掉；时间轴圆点是否改成强调色；正文行宽是否超 52em |
| 列表页 | 筛选是否还是胶囊；标签是否淡紫底；列表标题是否深色（模板常把链接设成主色） |
| 详情页 | 封面圆角与阴影是否归零；正文图是否有边框圆角 |
| 表单 | 输入框是否圆角 + 阴影；按钮是否还带 pill |

---

## 6. 边界：别为了"高级"牺牲可用性

- **对比度**：白字压深色图必须加遮罩，正文不用浅灰（≥ `#5c6169`）；
- **不许用 `opacity:0` 藏内容**等入场动画，禁 JS 时也要能读；
- **移动端保留呼吸感**：40px 压到 28px 就够，别再往下砍；
- **字号别为"高级感"缩到 12px**：正文 15~16px，标签 11.5~12.5px；
- 一次只改一层（令牌 → 布局 → 组件），改完截图对比，别一口气全上。

---

## 7. 验收

| 判据 | 命令 / 做法 |
|---|---|
| 主色不是紫/亮蓝 | 抓首屏 `getComputedStyle(document.documentElement).getPropertyValue('--color-brand')` |
| 没有 999px 圆角 | 同上查 `--radius-pill` 应为 `0px` |
| 首屏能说清业务 | 截图给非本行业的人看，问他"这家公司做什么" |
| 无摆拍图 | 人工过一遍所有 `<img>` |
| 全站一致 | 首页 / 内页 / 列表 / 详情 / 表单各截一张并排看 |

改完后把这份 CSS 存成「行业预设」（如「制造业官网」），下次同类客户直接套用再微调。
