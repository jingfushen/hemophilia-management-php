# 血友病管理系统 · 统一设计语言（Editorial / Classical Book）

全站页面（患者端、医生端、管理端、公开站点、医学影像与 AI 助手）统一使用一套暖纸色编辑风设计语言。

## 设计 Token

统一定义于 `common/editorial-theme.css`（患者端 `common/theme.css`、`common/patient-anthropic-overrides.css` 使用同一组色值）：

| 类别 | Token | 色值 |
| --- | --- | --- |
| 页面底色 | `--ed-bg` | `#f5f4ed` |
| 次级底色 | `--ed-bg-alt` / `--ed-bg-deep` | `#eee9df` / `#e8e6dc` |
| 卡片表面 | `--ed-surface` / `--ed-surface-strong` | `#faf9f5` / `#fffdf8` |
| 墨色文字 | `--ed-text` / `--ed-text-2` / `--ed-text-3` | `#141413` / `#5e5d59` / `#87867f` |
| 赤陶强调 | `--ed-accent` / `--ed-accent-strong` | `#c96442` / `#ad5034` |
| 主按钮炭黑 | `--ed-charcoal` / `--ed-charcoal-hover` | `#30302e` / `#3d3d3a` |
| 成功 | `--ed-success` | `#3d745b` |
| 警告 | `--ed-warning` | `#a56524` |
| 危险 | `--ed-danger` | `#b54a40` |
| 分割线 | `--ed-line` / `--ed-line-strong` | `rgba(77,76,72,.14)` / `.24` |

## 字体与形状

- 标题：`--ed-serif`（Iowan Old Style / Palatino Linotype / Songti SC / Georgia）
- 正文与控件：`--ed-sans`（Aptos / Segoe UI Variable / PingFang SC / Microsoft YaHei / system-ui）
- 间距与圆角：卡片 `16–22px`，控件 `10–12px`，徽标 `999px`
- 阴影：以 1px 暖色 ring + 柔和投影为主（`--ed-shadow-sm/md/lg`）
- 图标：统一使用本地 Lucide 线性图标（`common/lucide-safe.js` 负责动态 DOM 自动渲染）
- 装饰：古典医书边框（`patient-classical-book-frame-light/dark-v1.svg`）、植物分隔线（`patient-classical-divider-v1.svg`）与纸张/图谱底纹

## 页面接入

- 非患者端页面引入 `common/editorial-theme.css` 并使用 `--ed-*` token
- 患者端页面使用 `common/theme.css` + `common/patient-anthropic-overrides.css`（`data-patient-theme="anthropic"`）
- 医学影像 / MPR 使用暖炭色暗色诊断 token（`--bg-base #0d0d0c` 等），保持专业观片对比度
- 公开站点（`site/`、`docs.html`、`血友病系统介绍.html`、`nav.html`）沿用同一套暖纸、赤陶、衬线标题语言
