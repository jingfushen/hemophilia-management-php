# 🩸 血友病管理系统 — 技术文档 v3.3

> Hemophilia Management System | 最后更新: 2026-05-17 | 基于项目最新代码自动生成

---

## 目录

- [1. 系统架构概述](#1-系统架构概述)
  - [1.1 技术栈](#11-技术栈)
  - [1.2 项目结构](#12-项目结构)
  - [1.3 设计原则](#13-设计原则)
- [2. API 接口清单](#2-api-接口清单)
  - [2.1 认证模块 (Authentication)](#21-认证模块-authentication)
  - [2.2 患者信息模块](#22-患者信息模块)
  - [2.3 注射记录模块](#23-注射记录模块)
  - [2.4 留言模块](#24-留言模块)
  - [2.5 AI 助手模块](#25-ai-助手模块)
  - [2.6 风险监测模块（核心）](#26-风险监测模块核心)
  - [2.7 DICOM 医学影像模块](#27-dicom-医学影像模块)
  - [2.8 OCR 手术识别模块](#28-ocr-手术识别模块)
  - [2.9 语音识别模块](#29-语音识别模块)
  - [2.10 马塔西单抗监测模块](#210-马塔西单抗监测模块)
  - [2.11 医生管理后台 API](#211-医生管理后台-api)
  - [2.12 管理员后台 API](#212-管理员后台-api)
  - [2.13 其他接口](#213-其他接口)
- [3. 数据库设计](#3-数据库设计)
  - [3.1 ER 关系概览](#31-er-关系概览)
  - [3.2 表清单详情](#32-表清单详情)
  - [3.3 视图](#33-视图)
  - [3.4 数据库迁移](#34-数据库迁移)
- [4. 前端页面清单](#4-前端页面清单)
  - [4.1 患者端（PC/移动端自适应）](#41-患者端pc移动端自适应)
  - [4.2 医生端](#42-医生端)
  - [4.3 管理员端](#43-管理员端)
  - [4.4 微信小程序端](#44-微信小程序端)
  - [4.5 其他页面](#45-其他页面)
  - [4.6 公共资源](#46-公共资源)
- [5. 核心业务流程](#5-核心业务流程)
  - [5.1 患者注册与登录流程](#51-患者注册与登录流程)
  - [5.2 注射记录 → 活性预测流程](#52-注射记录--活性预测流程)
  - [5.3 手术监测完整流程（含OCR）](#53-手术监测完整流程含ocr)
  - [5.4 留言与回复流程](#54-留言与回复流程)
  - [5.5 AI 助手对话流程](#55-ai-助手对话流程)
  - [5.6 DICOM 影像上传与查看流程](#56-dicom-影像上传与查看流程)
  - [5.7 马塔西单抗保护期监测流程](#57-马塔西单抗保护期监测流程)
  - [5.8 出血后风险自动分析流程](#58-出血后风险自动分析流程)
- [6. 部署指南](#6-部署指南)
  - [6.1 环境要求](#61-环境要求)
  - [6.2 Nginx 配置要点](#62-nginx-配置要点)
  - [6.3 安装步骤](#63-安装步骤)
  - [6.4 目录安全](#64-目录安全)

---

## 1. 系统架构概述

### 1.1 技术栈

| 层 | 技术 | 版本/说明 |
|---|------|----------|
| 前端 | HTML5 + Vanilla JS + CSS3 | 多端适配（PC / 移动端 / 微信小程序），Vue 3 用于门户首页 |
| 后端 | PHP (原生) | 7.4+，PDO 预处理，JSON API，SSE 流式输出 |
| 数据库 | MySQL | 8.0，utf8mb4，InnoDB |
| Web服务器 | Nginx | 反向代理 + PHP-FPM |
| AI 能力 | 大语言模型 (流式) | SSE 流式输出，支持多模型切换，GLM-5V-Turbo 用于语音/图像识别 |
| PWA | Service Worker | 注射记录模块支持离线缓存 |

### 1.2 项目结构

```
localhost/
├── api/                        # 🔑 核心后端 API（统一入口层，42个PHP文件）
│   ├── includes/
│   │   ├── config.php          # 数据库连接、响应工具函数、安全函数
│   │   ├── security.php        # 安全工具类（XSS、CSRF、IP限制等）
│   │   ├── cache-wrapper.php   # 查询缓存包装器
│   │   ├── performance.php     # 性能监控工具
│   │   ├── performance-monitor.php  # 性能监控中间件
│   │   ├── api-response-optimizer.php  # API响应优化器
│   │   └── db-optimizer.php    # 数据库优化工具
│   ├── risk_monitoring.php     # ⭐ 风险监测核心API（~75KB，最大文件）
│   ├── send_ai_message_stream.php  # AI消息流式发送
│   ├── ocr_surgery.php         # OCR手术记录识别
│   ├── surgery_edit_api.php    # 手术记录独立编辑API
│   ├── dicom_optimized.php     # DICOM影像上传（优化版）
│   ├── dicom_download.php      # DICOM下载
│   ├── dicom_preview.php       # DICOM预览
│   ├── init_dicom.php          # DICOM初始化
│   ├── delete_dicom.php        # DICOM删除（代理层）
│   ├── get_patient_dicom.php   # DICOM列表查询（代理层）
│   ├── upload_dicom.php        # DICOM上传（代理层）
│   ├── upload_message_image.php # 留言图片上传（代理层）
│   ├── diagnostics.php         # 系统诊断
│   ├── cleanup_logs.php        # 日志清理
│   ├── clear_cache.php         # 缓存清理
│   ├── optimize_database.php   # 数据库优化
│   ├── export_db_schema.php    # 数据库schema导出
│   └── ...
│
├── patient-profile/                # 患者个人资料管理
│   ├── profile_mobile.html    # 移动端个人资料页
│   ├── api/
│   │   ├── get_patient_info.php
│   │   └── update_patient_info.php
│   └── css/
│
├── injection-activity/           # 注射记录 & 活性监测
│   ├── activity_mobile.html    # 活性动态页（移动端）
│   ├── info.html               # 患者注册页
│   ├── surgery_monitor.html    # 手术监测页（v1，301重定向到v2）
│   ├── surgery_monitor_v2.html # 手术监测页（v2，移动端优化）
│   ├── target_joint.html       # 靶关节管理（患者端）
│   ├── target_joint_management.html # 靶关节管理（小程序端）
│   ├── surgery_record_template.html # 手术记录模板
│   ├── sw.js                   # Service Worker（PWA）
│   ├── manifest.json           # PWA配置
│   ├── api/
│   │   ├── add_injection_record.php
│   │   ├── get_injection_records.php
│   │   ├── update_injection_record.php
│   │   ├── delete_injection_record.php
│   │   ├── export_pdf.php       # 注射记录PDF导出
│   │   ├── patient_login.php
│   │   └── patient_register.php
│   ├── css/
│   └── legal/
│
├── patient-messages/                    # 患者留言系统
│   ├── patient_dashboard.html  # 患者中心（新建留言）
│   ├── my_messages.html        # 我的留言列表
│   ├── patient_login.html      # 患者登录页
│   ├── local_upload.html       # 本地影像上传页
│   ├── api/
│   │   ├── submit_message.php
│   │   ├── get_patient_messages.php
│   │   ├── retract_message.php
│   │   ├── upload_message_image.php  # 留言图片上传（核心实现）
│   │   ├── upload_dicom.php          # DICOM上传（核心实现）
│   │   ├── get_patient_dicom.php     # DICOM列表（核心实现）
│   │   ├── delete_dicom.php          # DICOM删除（核心实现）
│   │   └── patient_login.php
│   ├── css/
│   └── uploads/
│
├── doctor-messages/                 # 医生查看&回复留言
│   ├── doctor_dashboard.html   # 医生留言工作台
│   ├── doctor_login.html       # 医生登录页
│   ├── api/
│   │   ├── doctor_login.php
│   │   ├── get_doctor_info.php
│   │   ├── get_messages.php
│   │   ├── reply_message.php
│   │   ├── search_patients.php    # 搜索患者
│   │   └── send_doctor_message.php # 医生主动发起留言
│   └── css/
│
├── doctor-management/                 # 医生管理后台
│   ├── doctor.html            # 医生管理面板主页
│   ├── login.html             # 医生后台统一登录入口
│   ├── api/
│   │   ├── patients.php       # 患者管理 CRUD
│   │   ├── records.php        # 注射记录管理 CRUD
│   │   ├── risk_monitoring.php # 风险监测（医生端）
│   │   ├── bleeding_report.php # 低风险出血事件报告
│   │   ├── bleeding_risk_analysis.php # 出血后风险自动分析
│   │   └── config.php
│   └── css/
│
├── admin-panel/                      # 超级管理员后台
│   ├── admin_dashboard.html   # 管理面板（Tailwind CSS）
│   ├── admin_login.html       # 管理员登录页
│   ├── doctor_invite_register.html # 医生邀请注册页（一次性token）
│   └── api/
│       ├── admin.php          # 管理员核心API
│       ├── doctors.php        # 医生管理
│       ├── patients.php       # 患者管理
│       ├── messages.php       # 留言管理
│       ├── logs.php           # 日志查询
│       ├── init_admin.php     # 管理员初始化
│       └── config.php
│
├── hemophilia-ai/                 # AI智能助手
│   ├── index.html              # AI对话界面
│   ├── style.css               # AI样式
│   ├── internal-medicine-guide.txt # 内科指南知识库
│   └── api/
│       ├── ai_chat.php         # AI聊天核心逻辑
│       ├── send_ai_message_stream.php # SSE流式发送
│       ├── send_ai_message.php # 非流式版本
│       ├── ai_add_injection_record.php # AI Agent专用-添加注射记录
│       └── get_patient_ai_data.php
│
├── marstacimab-monitor/           # 马塔西单抗保护期监测
│   ├── index.html              # 马塔西单抗监测界面
│   └── api/
│       ├── save_marstacimab.php        # 保存记录
│       ├── get_marstacimab_records.php # 查询记录
│       ├── update_marstacimab_record.php # 更新记录
│       └── delete_marstacimab_record.php # 删除记录
│
├── miniprogram/                      # 微信小程序端
│   ├── app.js
│   ├── app.json
│   ├── app.wxss
│   ├── project.config.json
│   ├── sitemap.json
│   ├── pages/
│   │   ├── index/             # 小程序首页
│   │   └── webview/           # WebView嵌入页
│   └── assets/
│
├── uni-ai-chat/                    # uni-app AI助手跨平台应用
│   └── (Vue 3组件、跨平台录音方案、SSE流式响应)
│
├── uni-app-new/                    # uni-app 完整血友病管理系统前端
│   └── (AI聊天、仪表板、注射记录、留言、手术监测、靶关节管理等)
│
├── medical-imaging/               # DICOM Web查看器
│   ├── index.html              # 影像主视图
│   ├── mpr.html                # MPR重建视图
│   ├── viewer.css
│   └── uploads/
│
├── half-life-calculator/           # 药代动力学计算器
│   ├── half_life_mobile.html   # 计算器主界面（含利用率/多次注射模块）
│   └── half_life_mobile.css
│
├── site/                       # 🆕 门户站点页面（Vue 3渲染）
│   ├── index.html              # 门户首页（原portal.html）
│   ├── about.html              # 项目介绍（原根目录about.html）
│   └── disclosure.html         # 利益披露（原根目录disclosure.html）
│
├── common/                     # 公共JS库
│   ├── auth.js                 # 认证工具
│   ├── network-optimizer.js    # 网络请求优化
│   ├── resource-optimizer.js   # 资源优化加载器（CDN缓存/慢网检测）
│   └── wx-h5-adapter.js        # 小程序H5适配器
│
├── assets/                     # 静态资源
│   ├── fontawesome/            # Font Awesome图标
│   ├── templates/              # Vue站点HTML模板
│   ├── vue.global.prod.js      # Vue 3 生产环境运行时
│   ├── vue-site-dark.css       # Vue门户站点暗色主题
│   ├── vue-site-runtime.js     # Vue门户运行时（路由、数据驱动）
│   └── style.css               # 全局样式
│
├── nginx/                      # Nginx配置
│   └── nginx.conf              # 站点配置（PHP-FPM upstream、FastCGI缓存、Gzip）
│
├── SQL/                        # 数据库脚本
│   ├── hemophilia_db.sql       # 数据库完整DDL
│   ├── add_bleeding_fields.sql # 添加出血字段
│   ├── add_dicom_batch_id.sql  # DICOM批次ID字段
│   ├── check_and_update_patient_messages.sql # 患者留言表更新
│   ├── patient_dicom_images.sql # DICOM影像表DDL
│   ├── performance_optimization.sql # 性能优化脚本
│   └── OPTIMIZATION_REPORT.md  # 优化报告
│
├── cache/                      # 查询缓存目录（21个缓存文件）
│
├── uploads/                    # 用户上传目录
│   ├── dicom/                  # DICOM影像
│   ├── ocr_temp/               # OCR临时文件
│   ├── reports/                # 生成的报告HTML
│   └── messages/               # 留言附件/图片
│
├── index.html                  # 系统首页重定向入口
├── nav.html                    # 🆕 三大模块导航页（医生管理、影像浏览器、药代动力学）
├── app.html                    # 移动端Shell（iframe + 底部导航）
├── docs.html                   # HTML版技术文档
├── hemophilia_db.sql           # 数据库完整DDL（根目录副本）
├── TECH_DOC.md                 # 技术文档（本文件）
├── 专利草案_血友病智能管理系统.md # 专利草案
├── package.json                # Node依赖（playwright-core）
└── package-lock.json
```

### 1.3 设计原则

- **手机号作为主键**：当前版本所有业务表使用 `phone`/`id`(varchar) 字段作为患者主键/唯一标识；SQL目录中已备有迁移到自增ID的脚本 (`migrate_to_auto_increment_id.sql`)
- **统一响应格式**：所有 API 返回 JSON：`{"success": bool, "message": string, "data": mixed}`
- **Action路由模式**：复合 API 通过 `?action=xxx` GET参数分发到对应处理函数
- **安全优先**：PDO预处理防注入、输入过滤、XSS转义、登录频率限制
- **多端共享API**：患者PC端、移动端、微信小程序共用同一套后端API
- **代理层模式**：`/api/` 下部分文件为代理层，转发到模块内实际实现（如 `upload_dicom.php` → `patient-messages/api/upload_dicom.php`）
- **PWA支持**：注射记录模块支持 Service Worker 离线缓存

---

## 2. API 接口清单

**基础路径**: `/api/` | Content-Type: `application/json` | 编码: UTF-8

### 2.1 认证模块 (Authentication)

#### POST patient_login.php — 患者登录

**请求:**
```json
POST /api/patient_login.php
Content-Type: application/json

{
  "phone": "13800138000",
  "password": "用户密码"
}
```

**响应:** success 时返回 patient 数据；失败时 success=false, message 包含错误原因

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| phone | string | 是 | 手机号（11位） |
| password | string | 是 | 登录密码 |

---

#### POST patient_register.php — 患者注册

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| phone | string | 是 | 手机号（作为主键） |
| password | string | 是 | 密码（需加密存储，至少6位） |
| name | string | 是 | 患者姓名 |
| gender | enum | 是 | 性别（male/female） |
| age | int | 是 | 年龄（0-120） |
| hemophilia_type | enum | 是 | 血友病类型（A/B/VWD） |
| province | string | 是 | 省份 |
| city | string | 是 | 城市 |
| inhibitor | int | 是 | 抑制物（0/1） |
| baseline_activity | decimal | 是 | 基础活性（0-100） |
| weight | decimal | 是 | 体重（0-300kg） |
| half_life | decimal | 否 | 半衰期（小时） |
| recovery_rate | decimal | 否 | 回收率（%） |

---

#### POST doctor_login.php — 医生登录

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| doctor_id / phone | string | 是 | 医生工号或手机号 |
| password | string | 是 | 密码 |

---

#### POST reset_passwords.php — 重置密码

---

### 2.2 患者信息模块

#### POST get_patient_info.php — 获取患者详细信息

获取患者详细信息（含活性数据、因子类型等）

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| phone | string | 是 | 患者手机号 |

---

#### POST update_patient_info.php — 更新患者资料

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| phone | string | 是 | 患者手机号 |
| name / weight / hemophilia_type ... | mixed | 部分 | 要更新的字段 |

---

#### POST get_doctor_info.php — 获取医生信息

---

#### POST get_patient_ai_data.php — 获取患者AI相关数据

用于AI助手上下文构建

---

### 2.3 注射记录模块

#### POST get_injection_records.php — 查询注射记录列表

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| phone | string | 是 | 患者手机号 |
| limit / offset | int | 否 | 分页参数 |

---

#### POST add_injection_record.php — 新增注射记录

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| phone | string | 是 | 患者手机号 |
| factor_type | enum | 是 | 因子类型（VIII/VIII_RECOMB/IX/IX_RECOMB/VWF） |
| injection_dosage | decimal | 是 | 剂量(IU) |
| injection_time | datetime | 是 | 注射时间 |
| injection_site | enum | 是 | 治疗类型（规律性替代治疗/出血后治疗/围手术期治疗） |
| bleeding_site | string | 否 | 出血部位（肩/肘/腕/髋/膝/踝/髂腰肌/其他肌肉） |
| bleeding_side | string | 否 | 出血侧（左/右） |
| post_injection_activity | decimal | 否 | 注射后活性(%) |
| notes | text | 否 | 备注 |

---

#### POST update_injection_record.php — 更新注射记录

---

#### POST delete_injection_record.php — 删除注射记录

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| id | int | 是 | 记录ID |
| phone | string | 是 | 归属校验 |

---

#### GET export_pdf.php — 导出注射记录PDF

生成打印优化的HTML页面，浏览器可直接"打印为PDF"

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| patient_id | string | 是 | 患者ID |

---

### 2.4 留言模块

#### POST submit_message.php — 患者提交留言给医生

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| patient_id (phone) | string | 是 | 患者手机号 |
| content | text | 是 | 留言内容 |
| department | string | 是 | 咨询科室（血液内科/关节与运动医学科/康复科/普通外科/牙科/心理与精神科/神经内科或外科） |
| antibody | enum | 是 | 是否有抗体（yes/no） |
| images | json | 否 | 图片URL数组 |
| dicom_batch_id | string | 否 | 关联的DICOM批次ID |

---

#### POST get_messages.php — 医生端获取所有留言列表

含回复状态

---

#### POST get_patient_messages.php — 患者端获取自己的留言及医生回复

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| patient_id (phone) | string | 是 | 患者手机号 |

---

#### POST reply_message.php — 医生回复留言

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| message_id | int | 是 | 留言ID |
| doctor_id | string | 是 | 医生ID |
| content | text | 是 | 回复内容 |

---

#### POST retract_message.php — 撤回已发送的留言

患者端操作

---

#### POST upload_message_image.php — 上传留言图片

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| file | file | 是 | 图片文件（JPG/PNG/GIF/WebP/BMP，最大10MB） |

**响应:** `{ "success": true, "data": { "url": "/uploads/messages/xxx.jpg" } }`

---

#### GET search_patients.php — 医生搜索患者

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| keyword | string | 是 | 搜索关键词（姓名/手机号） |
| limit | int | 否 | 返回数量（默认10，最大50） |

---

#### POST send_doctor_message.php — 医生主动给患者留言

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| doctor_id | string | 是 | 医生ID |
| patient_id | string | 是 | 患者ID |
| content | text | 是 | 留言内容（≤2000字） |

---

### 2.5 AI 助手模块

#### ⭐ POST send_ai_message_stream.php — AI消息流式发送（SSE）

> **[SSE流式]** 发送消息给AI并接收流式回复

**请求:**
```json
POST /api/send_ai_message_stream.php
Content-Type: application/json

{
  "phone": "13800138000",
  "message": "用户输入的消息",
  "conversation_id": "可选-会话ID用于续接上下文"
}
```

**响应** (`text/event-stream`):
```
data: {"type":"token","content":"思"}
data: {"type":"token","content":"考"}
data: {"type":"token","content":"中"}
...
data: {"type":"done","conversation_id":"xxx"}
```

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| phone | string | 是 | 用户手机号 |
| message | string | 是 | 用户消息内容 |
| conversation_id | string | 否 | 会话ID（多轮对话） |

> ⚠️ **注意**: 此接口为 SSE 流式接口，前端需使用 EventSource 或 fetch+ReadableStream 接收。AI后端在 `hemophilia-ai/api/ai_chat.php` 中实现。

---

#### POST send_ai_message.php — 非流式版本AI消息

兼容旧客户端

---

#### POST hemophilia-ai/api/ai_chat.php — AI聊天核心逻辑

处理提示词路由、调用LLM、返回结果

---

#### POST hemophilia-ai/api/ai_add_injection_record.php — AI Agent专用添加注射记录

支持AI助手直接调用添加注射记录，支持两种模式：HTTP POST外部调用 和 函数内部直接调用

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| patient_id | string | 是 | 患者ID |
| dosage | decimal | 是 | 注射剂量(IU) |
| injection_site | string | 是 | 注射原因（规律性替代治疗/出血后治疗/围手术期治疗） |
| factor_type | string | 否 | 因子类型（自动推断） |
| brand_name | string | 否 | 药品品牌名 |
| post_injection_activity | decimal | 否 | 注射后活性（自动估算） |
| bleeding_site | string | 否 | 出血部位 |
| bleeding_side | string | 否 | 出血侧 |
| injection_time | datetime | 否 | 注射时间（默认当前） |

---

### 2.6 风险监测模块（核心）

> ★ 这是本系统的核心模块，包含最多的业务逻辑。
> 所有接口通过 `risk_monitoring.php?action=xxx` 路由。

##### GET risk_monitoring?action=list_alerts — 获取风险预警列表

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| patient_id (phone) | string | 条件 | 筛选特定患者 |
| status | string | 否 | open/closed/all |

---

##### GET risk_monitoring?action=list_surgery — 获取手术监测记录列表

---

##### GET risk_monitoring?action=list_target_joint — 获取靶关节记录列表

---

##### GET risk_monitoring?action=dashboard_stats — 获取风险仪表盘统计数据

---

##### POST risk_monitoring?action=create_alert — 手动创建风险预警

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| patient_id (phone) | string | 是 | 患者手机号 |
| risk_level | enum | 是 | low/medium/high/critical |
| risk_type | enum | 是 | 见下方枚举表 |
| description | string | 是 | 预警描述 |

**risk_type 枚举值：**
`bleeding_event` | `bleeding_treatment` | `surgery_risk_monitor` | `adverse_event` | `emergency_event` | `target_joint_risk` | `suspected_inhibitor_risk` | `frequency_eval` | `manual`

---

##### ⭐ POST risk_monitoring?action=create_surgery_case — 创建手术监测病例（核心）

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| patient_id (phone) | string | 是 | 患者手机号 |
| surgery_type | string | 是 | 手术类型 |
| surgery_date | date | 是 | 手术日期 |
| hospital | string | 是 | 医院名称 |
| surgeon | string | 否 | 主刀医生 |
| pain_level | int | 否 | 疼痛等级(1-10) |
| post_op_feeling | string | 否 | 术后感受 |
| source_type | string | 否 | 来源：manual / ocr |
| ocr_text | string | 否 | OCR识别原文（source_type=ocr时） |
| diagnosis | text | 否 | 诊断 |
| anesthesia_method | string | 否 | 麻醉方式 |
| factor_type | string | 否 | 因子类型 |
| factor_dosage | string | 否 | 因子剂量 |
| factor_replacement | text | 否 | 因子替代方案 |
| surgery_findings | text | 否 | 术中发现 |
| post_op_plan | text | 否 | 术后计划 |

**返回数据包含：**
`{ surgery_case_id, high_risk_until(高风险截止日期), html_link(报告链接), source_type, is_recent_surgery, record_type, post_op_feeling, pain_level }`

---

##### POST risk_monitoring?action=update_surgery_case — 更新手术监测记录

补充术后感受、疼痛等级等

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| surgery_case_id | int | 是 | 手术记录ID |
| pain_level | int | 否 | 更新疼痛等级 |
| post_op_feeling | string | 否 | 更新术后感受 |

---

##### POST surgery_edit_api.php — 独立手术记录编辑API

专用于修改手术记录场景，支持更多字段编辑

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| surgery_case_id | int | 是 | 手术记录ID |
| patient_id | string | 否 | 归属校验 |
| surgery_date / hospital_name / surgeon_name / surgery_name / ... | mixed | 部分 | 可编辑字段 |

---

##### POST risk_monitoring?action=close_surgery_monitoring — 关闭手术监测

提前结束高风险窗口

---

##### POST risk_monitoring?action=delete_surgery_case — 删除手术监测记录

---

##### POST risk_monitoring?action=generate_bleeding_report — 生成出血风险评估报告HTML

---

##### POST risk_monitoring?action=auto_detect_bleeding — 自动检测出血事件

基于注射记录分析

---

##### POST risk_monitoring?action=report_adverse_event — 上报不良事件

---

##### POST risk_monitoring?action=evaluate_bleeding_frequency — 评估出血频率

用于 inhibitor 风险判断

---

##### POST risk_monitoring?action=submit_target_joint — 提交靶关节评估记录

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| patient_id (phone) | string | 是 | 患者手机号 |
| joint_site | string | 是 | 关节部位（左膝/右踝等） |
| joint_status | string | 是 | 关节状态 |

---

##### POST risk_monitoring?action=delete_target_joint — 删除靶关节记录

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| id | int | 是 | 记录ID |
| patient_id (phone) | string | 是 | 归属校验 |

---

##### POST risk_monitoring?action=run_automation — 运行自动化规则引擎

自动创建预警、关闭过期记录等

---

##### POST risk_monitoring?action=close_alert — 关闭单条风险预警

---

##### POST risk_monitoring?action=close_alerts_batch — 批量关闭风险预警

---

##### POST risk_monitoring?action=generate_message_link — 主动生成建议联系医生的链接

根据风险情况

---

### 2.7 DICOM 医学影像模块

#### POST dicom_optimized.php — 上传DICOM影像文件（优化版）

支持分片上传

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| phone | string | 是 | 患者手机号 |
| file | file | 是 | DICOM 文件（multipart/form-data） |
| batch_id | string | 否 | 批次ID（关联同一次检查的多张影像） |

---

#### POST upload_dicom.php — DICOM影像上传（文件夹/多文件）

核心实现在 `patient-messages/api/upload_dicom.php`

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| patient_id | string | 是 | 患者ID |
| files[] | file[] | 是 | 上传的文件数组 |
| folder_name | string | 否 | 文件夹名称 |
| notes | text | 否 | 备注说明 |
| relative_paths[] | string[] | 否 | 文件相对路径（保持目录结构） |
| batch_id | string | 否 | 批次ID（队列上传） |

**响应:** `{ "success": true, "data": { "batch_id", "uploaded_count", "total_size" } }`

---

#### GET get_patient_dicom.php — 获取患者DICOM影像列表

核心实现在 `patient-messages/api/get_patient_dicom.php`

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| patient_id | string | 是 | 患者ID |
| batch_id | string | 否 | 指定批次 |
| page | int | 否 | 页码（默认1） |
| limit | int | 否 | 每页数量（默认20，最大100） |

**响应:** `{ "success": true, "data": { "batches": [...], "total", "page", "limit" } }`

---

#### POST delete_dicom.php — 删除DICOM批次

核心实现在 `patient-messages/api/delete_dicom.php`

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| patient_id | string | 是 | 患者ID |
| dicom_batch_id | string | 是 | DICOM批次ID |

---

#### GET dicom_preview.php?id=xxx — 预览DICOM影像元数据信息

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| id | int | 是 | 影像记录ID |

---

#### GET dicom_download.php?id=xxx — 下载原始DICOM文件

---

#### POST init_dicom.php — 初始化DICOM上传会话

获取批次ID和上传策略

---

### 2.8 OCR 手术识别模块

#### ⭐ POST ocr_surgery.php — OCR识别手术记录图片并结构化提取

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| image | file | 是 | 手术记录图片 |
| patient_id (phone) | string | 是 | 患者手机号 |

> 返回结构化的手术信息（手术名称、日期、医院、医生等），可直接传入 `create_surgery_case` 完成入库。

---

### 2.9 马塔西单抗监测模块

> 🆕 Marstacimab（马塔西单抗）保护期监测模块

#### POST marstacimab-monitor/api/save_marstacimab.php — 保存马塔西单抗注射记录

| 参数 | 类型 | 必填 | 说明 |
|------|------|------|------|
| patient_id | string | 是 | 患者ID |
| drug_spec_mg | int | 否 | 药物规格（150mg维持/300mg负荷，默认150） |
| injection_time | datetime | 是 | 注射时间 |
| notes | text | 否 | 备注 |

---

#### GET marstacimab-monitor/api/get_marstacimab_records.php — 查询马塔西单抗记录

---

#### POST marstacimab-monitor/api/update_marstacimab_record.php — 更新记录

---

#### POST marstacimab-monitor/api/delete_marstacimab_record.php — 删除记录

---

### 2.11 医生管理后台 API

> 位于 `doctor-management/api/`，使用 Action 路由模式

#### patients.php — 患者管理

| Action | 方法 | 说明 |
|--------|------|------|
| list | GET | 获取患者列表 |
| detail | GET | 获取患者详情 |
| search | GET | 搜索患者 |
| stats | GET | 获取患者统计 |
| create | POST | 创建患者 |
| update | POST | 更新患者 |

**请求参数示例 (list action):**
```http
GET /doctor-management/api/patients.php?action=list&page=1&pageSize=20
Authorization: Bearer {医生token}
```

**响应示例:**
```json
{
  "success": true,
  "data": {
    "list": [
      {
        "id": "13800138000",
        "phone": "13800138000",
        "name": "张三",
        "gender": "male",
        "age": 35,
        "hemophilia_type": "A",
        "province": "北京",
        "city": "北京市",
        "baseline_activity": 12.5,
        "half_life": 8.2,
        "recovery_rate": 95.0,
        "weight": 70.5,
        "inhibitor": 0,
        "registration_date": "2026-03-15 10:30:00"
      }
    ],
    "total": 45,
    "page": 1,
    "pageSize": 20
  }
}
```

**前端调用示例 (JavaScript):**
```javascript
// 获取患者列表
async function fetchPatientList(page = 1, pageSize = 20) {
  try {
    const response = await fetch(`/doctor-management/api/patients.php?action=list&page=${page}&pageSize=${pageSize}`, {
      method: 'GET',
      headers: {
        'Authorization': `Bearer ${getDoctorToken()}`,
        'Content-Type': 'application/json'
      }
    });
    const result = await response.json();
    if (result.success) {
      return result.data;
    } else {
      console.error('获取患者列表失败:', result.message);
      return null;
    }
  } catch (error) {
    console.error('网络错误:', error);
    return null;
  }
}
```

---

#### records.php — 注射记录管理

| Action | 方法 | 说明 |
|--------|------|------|
| list | GET | 获取注射记录列表 |
| patient | GET | 获取指定患者的注射记录 |
| detail | GET | 获取记录详情 |
| stats | GET | 获取注射统计 |
| create | POST | 创建注射记录 |
| update | POST | 更新注射记录 |

**请求参数示例 (list action):**
```http
GET /doctor-management/api/records.php?action=list&page=1&pageSize=20&patientName=张&factorType=VIII&dateFrom=2026-01-01&dateTo=2026-04-09
Authorization: Bearer {医生token}
```

**响应示例:**
```json
{
  "success": true,
  "data": {
    "list": [
      {
        "id": 123,
        "patient_id": "13800138000",
        "patient_name": "张三",
        "injection_time": "2026-04-08 14:30:00",
        "injection_dosage": 2500.0,
        "factor_type": "VIII",
        "post_injection_activity": 85.5,
        "injection_site": "出血后治疗",
        "bleeding_site": "右膝",
        "bleeding_side": "右",
        "notes": "关节出血后治疗",
        "recorded_by": "患者本人",
        "created_at": "2026-04-08 14:35:00"
      }
    ],
    "total": 120,
    "page": 1,
    "pageSize": 20
  }
}
```

**前端调用示例 (JavaScript):**
```javascript
// 获取注射记录列表
async function fetchInjectionRecords(filters = {}) {
  const params = new URLSearchParams();
  params.append('action', 'list');
  params.append('page', filters.page || 1);
  params.append('pageSize', filters.pageSize || 20);
  if (filters.patientName) params.append('patientName', filters.patientName);
  if (filters.factorType) params.append('factorType', filters.factorType);
  if (filters.dateFrom) params.append('dateFrom', filters.dateFrom);
  if (filters.dateTo) params.append('dateTo', filters.dateTo);

  try {
    const response = await fetch(`/doctor-management/api/records.php?${params.toString()}`, {
      method: 'GET',
      headers: {
        'Authorization': `Bearer ${getDoctorToken()}`,
        'Content-Type': 'application/json'
      }
    });
    const result = await response.json();
    if (result.success) {
      return result.data;
    } else {
      console.error('获取注射记录失败:', result.message);
      return null;
    }
  } catch (error) {
    console.error('网络错误:', error);
    return null;
  }
}
```

---

#### bleeding_report.php — 低风险出血事件报告

| Action | 方法 | 说明 |
|--------|------|------|
| generate | POST | 生成低风险出血事件HTML报告 |
| list | GET | 获取报告列表 |
| view | GET | 查看/重新获取报告内容 |

---

#### bleeding_risk_analysis.php — 出血后风险自动分析

| Action | 方法 | 说明 |
|--------|------|------|
| analyze | POST | 出血后风险分析（抑制物风险+靶关节风险） |

**分析规则：**
- 抑制物风险评估：30天内出血次数 > 4 → 生成疑似抑制物风险预警
- 靶关节风险评估：180天内同一部位出血 ≥ 3次 → 自动提交靶关节记录 + 生成预警

---

### 2.12 管理员后台 API

> 位于 `admin-panel/api/`

| API | 方法 | 说明 |
|-----|------|------|
| admin.php | POST | 管理员核心操作（登录、统计等） |
| doctors.php | GET/POST | 医生管理（CRUD、邀请注册token生成） |
| patients.php | GET/POST | 患者管理 |
| messages.php | GET | 留言管理/统计 |
| logs.php | GET | 登录日志、API日志查询 |
| init_admin.php | POST | 初始化管理员账户 |

---

### 2.13 其他接口

| 接口 | 方法 | 说明 |
|------|------|------|
| check_db | POST | 数据库健康检查（连接测试、表完整性验证） |
| performance-monitor | POST | 性能监控端点（慢查询、API响应时间） |
| diagnostics | POST | 系统诊断信息（PHP版本、扩展、内存等） |
| clear_cache | POST | 清除查询缓存 |
| optimize_database | POST | 执行数据库优化（ANALYZE/OPTIMIZE TABLE） |
| cleanup_logs | POST | 清理过期日志数据 |

---

## 3. 数据库设计

**数据库名**: `hemophilia_db` | **字符集**: `utf8mb4` | **引擎**: `InnoDB`

### 3.1 ER 关系概览

```
                    ┌─────────────────┐
                    │    admins       │
                    │  (id AUTO PK)   │
                    └────────┬────────┘
                             │
         ┌───────────────────┼───────────────────┐
         │                   │                   │
         ▼                   ▼                   ▼
┌─────────────────┐  ┌──────────────┐  ┌──────────────────┐
│    doctors      │  │   patients   │  │ doctor_invites   │
│  (id varchar PK)│◄─┤ (id varchar  │  │  (token)         │
│  phone UNIQUE   │  │  PK=phone)   │  └──────────────────┘
│  name,hospital  │  │ name,hemo_   │
│  department     │  │ type,weight  │
│  status         │  │ inhibitor,   │
└────────┬────────┘  │ baseline_act │
         │           └──────┬───────┘
         │                  │
         │     ┌────────────┼────────────┬──────────────────┬────────────────┐
         │     │            │            │                  │                │
         │     ▼            ▼            ▼                  ▼                ▼
         │ ┌──────────┐ ┌───────────┐ ┌──────────┐  ┌──────────────┐ ┌───────────────┐
         │ │doctor_   │ │patient_   │ │target_   │  │surgery_      │ │marstacimab_   │
         │ │replies   │ │messages   │ │joint_    │  │monitoring    │ │records        │
         │ │msg_id(FK)│ │patient_id │ │records   │  │patient_id(FK)│ │patient_id(FK) │
         │ │doctor_id │ │(FK→id)   │ │patient_  │  │high_risk_    │ │drug_spec_mg   │
         │ │(FK)      │ │department │ │id(FK)    │  │until         │ │injection_time │
         │ │          │ │antibody   │ │site_name │  │source_type   │ │is_protected   │
         │ │          │ │images(JSON)│ │bleeding_ │  │diagnosis     │ └───────────────┘
         │ │          │ │dicom_batch│ │count_6m  │  │anesthesia    │
         │ └──────────┘ └─────┬─────┘ └──────────┘  └────────┬─────┘
         │                     │                      │
         ▼                     ▼                      ▼
   ┌──────────┐         ┌────────────┐        ┌──────────────┐
   │injection_│         │patient_    │        │risk_alerts   │
   │records   │         │activity    │        │risk_level    │
   │patient_id│         │patient_id  │        │risk_type     │
   │factor_   │         │current_    │        │title,content │
   │type,dose │         │activity    │        │html_link     │
   │bleeding_ │         │measured_   │        │source        │
   │site,side │         │method      │        └──────────────┘
   └──────────┘         └─────┬──────┘
                              │
                              ▼
                       ┌──────────────────┐
                       │patient_dicom_    │
                       │images            │
                       │patient_id(FK)    │
                       │file_path,        │
                       │upload_batch_id   │
                       │modality,         │
                       │study_instance_uid│
                       └──────────────────┘

  辅助表:
  ├─ bleeding_event_reports    出血事件报告
  ├─ adverse_event_reports     不良事件报告
  ├─ login_attempts / login_logs  登录审计
  ├─ query_cache               查询缓存
  └─ api_request_logs / slow_query_logs  性能监控
```

### 3.2 表清单详情

#### patients — 患者基本信息表（核心主表）

| 字段 | 类型 | 说明 |
|------|------|------|
| id | VARCHAR(11) PK | 患者ID（手机号） |
| phone | VARCHAR(11) | 手机号（登录账号） |
| password | VARCHAR(255) | 密码（哈希加密存储） |
| name | VARCHAR(50) | 姓名 |
| gender | ENUM('male','female') | 性别 |
| age | INT | 年龄 |
| hemophilia_type | ENUM('A','B','VWD') | 血友病类型 |
| province | VARCHAR(50) | 省份 |
| city | VARCHAR(50) | 城市 |
| half_life | DECIMAL(5,2) | 半衰期（小时） |
| recovery_rate | DECIMAL(5,2) | 回收率（%） |
| inhibitor | TINYINT(1) | 是否有抑制物（0=无，1=有） |
| baseline_activity | DECIMAL(5,2) | 基础活性（%） |
| weight | DECIMAL(5,2) | 体重(kg) |
| registration_date | TIMESTAMP | 注册时间 |

---

#### doctors — 医生信息表

| 字段 | 类型 | 说明 |
|------|------|------|
| id | VARCHAR(11) PK | 医生ID（手机号） |
| phone | VARCHAR(11) UNIQUE | 手机号（登录账号） |
| password | VARCHAR(255) | 密码（哈希加密存储） |
| name | VARCHAR(50) | 姓名 |
| hospital | VARCHAR(100) | 隶属医院 |
| department | VARCHAR(50) | 科室 |
| status | TINYINT(4) | 账号状态（0=禁用，1=启用） |
| created_at / updated_at | TIMESTAMP | 时间戳 |

---

#### injection_records — 注射记录表

| 字段 | 类型 | 说明 |
|------|------|------|
| id | INT AUTO_INCREMENT PK | 自增ID |
| patient_id | VARCHAR(11) | 患者ID FK→patients.id |
| injection_time | DATETIME | 注射时间 |
| injection_dosage | DECIMAL(8,2) | 注射剂量(IU) |
| factor_type | ENUM('VIII','VIII_RECOMB','IX','IX_RECOMB','VWF') | 因子类型 |
| current_activity | DECIMAL(5,2) | 注射后当前活性(%) |
| post_injection_activity | DECIMAL(5,2) | 注射后活性(%) |
| injection_site | ENUM('规律性替代治疗','出血后治疗','围手术期治疗') | 治疗类型 |
| bleeding_site | VARCHAR(20) | 出血部位（肩/肘/腕/髋/膝/踝/髂腰肌/其他肌肉） |
| bleeding_side | VARCHAR(4) | 出血侧（左/右） |
| notes | TEXT | 备注说明 |
| recorded_by | VARCHAR(50) | 记录人员 |
| created_at / updated_at | TIMESTAMP | 时间戳 |

---

#### patient_activity — 患者因子活性动态表

| 字段 | 类型 | 说明 |
|------|------|------|
| id | INT AUTO_INCREMENT PK | 自增ID |
| patient_id | VARCHAR(11) | 患者ID |
| current_activity | DECIMAL(5,2) | 当前活性水平(%) |
| measured_time | DATETIME | 测量时间 |
| measurement_method | ENUM('laboratory','estimate') | 测量方式 |
| notes | VARCHAR(255) | 备注 |

---

#### patient_messages — 患者留言表

| 字段 | 类型 | 说明 |
|------|------|------|
| id | INT AUTO_INCREMENT PK | 自增ID |
| patient_id | VARCHAR(11) | 患者ID FK（可为空，支持游客留言） |
| patient_name | VARCHAR(50) | 患者姓名 |
| phone | VARCHAR(11) | 联系电话 |
| age | INT | 年龄 |
| province | VARCHAR(50) | 省份 |
| city | VARCHAR(50) | 城市 |
| antibody | ENUM('yes','no') | 是否有抗体 |
| department | VARCHAR(50) | 咨询科室 |
| medical_insurance_type | VARCHAR(50) | 医保类型 |
| content | TEXT | 留言内容 |
| images | JSON | 图片URL数组 |
| dicom_batch_id | VARCHAR(64) | 关联DICOM批次ID |
| status | ENUM('pending','replied','withdrawn') | 状态 |
| created_at / updated_at | TIMESTAMP | 时间戳 |

---

#### doctor_replies — 医生回复表

| 字段 | 类型 | 说明 |
|------|------|------|
| id | INT AUTO_INCREMENT PK | 自增ID |
| message_id | INT | 关联留言ID FK→patient_messages.id（ON DELETE CASCADE） |
| doctor_id | INT | 医生ID FK→doctors.id |
| reply_content | TEXT | 回复内容 |
| created_at / updated_at | TIMESTAMP | 时间戳 |

---

#### surgery_monitoring — 手术监测表（核心业务表）

| 字段 | 类型 | 说明 |
|------|------|------|
| id | INT AUTO_INCREMENT PK | 自增ID |
| patient_id | VARCHAR(11) | 患者ID |
| surgery_date | DATETIME | 手术日期 |
| hospital_name | VARCHAR(255) | 医院名称 |
| surgeon_name | VARCHAR(100) | 主刀医生 |
| surgery_name | VARCHAR(255) | 手术名称 |
| post_op_feeling | TEXT | 术后感受 |
| pain_level | VARCHAR(16) | 疼痛等级 |
| surgery_history_html_link | VARCHAR(500) | 报告HTML路径 |
| high_risk_until | DATETIME | 高风险窗口截止日 |
| is_high_risk | TINYINT(1) | 是否高风险 |
| monitor_status | VARCHAR(16) | 监测状态（active/closed） |
| source_type | VARCHAR(32) | 来源(manual/ocr) |
| record_type | VARCHAR(16) | 记录类型(recent/...) |
| diagnosis | TEXT | 诊断 |
| anesthesia_method | VARCHAR(100) | 麻醉方式 |
| factor_type | VARCHAR(50) | 因子类型 |
| factor_dosage | VARCHAR(100) | 因子剂量 |
| factor_replacement | TEXT | 因子替代方案 |
| surgery_findings | TEXT | 术中发现 |
| post_op_plan | TEXT | 术后计划 |
| ai_confidence | INT | AI识别置信度 |
| created_at / updated_at | TIMESTAMP | 时间戳 |

---

#### target_joint_records — 靶关节评估记录表

| 字段 | 类型 | 说明 |
|------|------|------|
| id | INT AUTO_INCREMENT PK | 自增ID |
| patient_id | VARCHAR(11) | 患者ID |
| site_name | VARCHAR(100) | 关节部位 |
| bleeding_count_6m | INT | 6个月内出血次数 |
| is_pseudotumor | TINYINT(1) | 是否假肿瘤 |
| notes | TEXT | 备注 |
| created_at / updated_at | TIMESTAMP | 时间戳 |

---

#### risk_alerts — 风险预警表

| 字段 | 类型 | 说明 |
|------|------|------|
| id | INT AUTO_INCREMENT PK | 自增ID |
| patient_id | VARCHAR(11) | 患者ID |
| doctor_id | INT | 医生ID（可为空） |
| risk_type | VARCHAR(64) | 风险类型 |
| risk_level | VARCHAR(16) | 风险等级 |
| title | VARCHAR(255) | 预警标题 |
| content | TEXT | 预警内容 |
| html_link | VARCHAR(500) | 报告链接 |
| status | VARCHAR(16) | 状态（open/closed） |
| source | VARCHAR(32) | 来源 |
| source_record_id | INT | 来源记录ID |
| closed_at | TIMESTAMP | 关闭时间 |
| closed_by | INT | 关闭人 |
| created_at / updated_at | TIMESTAMP | 时间戳 |

---

#### marstacimab_records — 马塔西单抗注射记录表 🆕

| 字段 | 类型 | 说明 |
|------|------|------|
| id | INT UNSIGNED AUTO_INCREMENT PK | 记录ID |
| patient_id | VARCHAR(11) | 患者ID（手机号） |
| drug_spec_mg | INT | 药物规格（150mg维持/300mg负荷） |
| injection_time | DATETIME | 注射时间 |
| is_protected | TINYINT(1) | 是否在保护期内（168小时） |
| notes | TEXT | 备注 |
| created_at / updated_at | TIMESTAMP | 时间戳 |

---

#### patient_dicom_images — DICOM影像存储表

| 字段 | 类型 | 说明 |
|------|------|------|
| id | INT AUTO_INCREMENT PK | 自增ID |
| patient_id | VARCHAR(11) | 患者ID |
| study_instance_uid | VARCHAR(128) | DICOM Study Instance UID |
| series_instance_uid | VARCHAR(128) | DICOM Series Instance UID |
| sop_instance_uid | VARCHAR(128) | DICOM SOP Instance UID |
| folder_name | VARCHAR(255) | 文件夹名称 |
| file_name | VARCHAR(255) | 原始文件名 |
| file_path | VARCHAR(500) | 存储路径 |
| file_size | BIGINT | 文件大小(bytes) |
| file_type | VARCHAR(50) | 文件类型（dicom/jpg/png等） |
| modality | VARCHAR(16) | 影像模式（CT/MR/CR/DR/US等） |
| patient_name_dicom | VARCHAR(100) | DICOM中的患者姓名 |
| study_date | DATE | 检查日期 |
| study_description | VARCHAR(255) | 检查描述 |
| series_description | VARCHAR(255) | 序列描述 |
| institution_name | VARCHAR(100) | 医疗机构名称 |
| upload_batch_id | VARCHAR(64) | 上传批次ID |
| status | ENUM('active','deleted') | 文件状态 |
| notes | TEXT | 备注 |
| created_at / updated_at | TIMESTAMP | 时间戳 |

---

#### 其他辅助表

| 表名 | 说明 |
|------|------|
| bleeding_event_reports | 出血事件报告表（含 bleeding_site, bleeding_side, factor_type, injection_dosage, post_injection_activity） |
| adverse_event_reports | 不良事件报告表（含 severity, need_doctor_intervention, source_type） |
| admins | 管理员账户表（id AUTO_INCREMENT, username, role: super_admin/doctor/nurse） |
| doctor_invites | 医生邀请码表（token, hospital, department, expires_at, used_doctor_id） |
| login_attempts / login_logs | 登录安全审计表 |
| query_cache | 查询缓存表 |
| api_request_logs / slow_query_logs | 性能监控日志表 |

### 3.3 视图

| 视图名 | 用途 |
|--------|------|
| `v_messages_with_replies` | 留言+回复联合视图（含患者姓名、医生姓名） |
| `v_patient_dicom_batches` | DICOM影像按批次聚合视图 |
| `v_patient_full_info` | 患者完整信息视图（关联活性、注射等） |

### 3.4 数据库迁移

项目提供了两个迁移脚本：

1. **`fix_injection_patient_id_type.sql`** — 修复 `patient_id` 数据类型不一致
   - 将 `injection_records`, `patient_activity`, `patient_dicom_images`, `patient_messages` 表中的 `patient_id` 从 `int(11)` 改为 `varchar(11)`，与 `patients.id` 保持一致

2. **`migrate_to_auto_increment_id.sql`** — 手机号主键 → 自增ID 迁移（备用）
   - 将 `patients.id` 从 `varchar(11)` 迁移为 `int(11) AUTO_INCREMENT`
   - 将 `doctors.id` 从 `varchar(11)` 迁移为 `int(11) AUTO_INCREMENT`
   - 同步更新所有子表外键字段
   - ⚠️ 此脚本为未来迁移方案，当前生产环境未执行

---

## 4. 前端页面清单

### 4.1 门户与导航

| 页面 | 功能说明 |
|------|---------|
| 📄 `index.html` | 系统入口重定向页 |
| 🧭 `nav.html` | **三大模块导航页** — 医生管理系统、医学影像浏览器、药代动力学计算器的统一入口（深色玻璃态卡片设计） |
| 📄 `site/index.html` | 门户首页（Vue 3 渲染，原 portal.html） |
| 📄 `site/about.html` | 项目介绍页 |
| 📄 `site/disclosure.html` | 利益披露与隐私政策 |
| 📱 `app.html` | 移动端 Shell（iframe + 底部5Tab导航：首页/注射/留言/AI/我的） |

### 4.2 患者端（PC/移动端自适应）

| 页面 | 功能说明 |
|------|---------|
| 📄 `index.html` | 系统入口重定向 |
| 📱 `app.html` | 移动端 Shell（iframe + 底部导航） |
| 👤 `patient-profile/profile_mobile.html` | 个人资料编辑（姓名、体重、因子类型、半衰期、回收率等） |
| 💉 `injection-activity/activity_mobile.html` | 因子活性动态曲线图（基于注射记录计算半衰期） |
| 💉 `injection-activity/info.html` | 患者注册页 |
| 💉 `injection-activity/target_joint.html` | 靶关节管理（患者PC端） |
| 💉 `injection-activity/target_joint_management.html` | 靶关节管理（小程序/H5端） |
| 🏥 `injection-activity/surgery_monitor_v2.html` | 手术监测中心（手动录入/OCR识别/查看/编辑/删除手术记录） |
| 💬 `patient-messages/patient_dashboard.html` | 患者中心（新建留言，含科室选择、抗体信息、图片上传、DICOM关联） |
| 💬 `patient-messages/my_messages.html` | 我的留言列表（含医生回复） |
| 💬 `patient-messages/patient_login.html` | 患者登录页（含模块快捷入口） |
| 💬 `patient-messages/local_upload.html` | 本地影像上传页 |
| 🤖 `hemophilia-ai/index.html` | AI智能助手对话界面 — 流式对话、快捷提示词气泡、语音输入 |
| 🖼️ `medical-imaging/index.html` | DICOM影像Web查看器 — 上传/预览/下载医学影像 |
| 💊 `marstacimab-monitor/index.html` | 马塔西单抗保护期监测 — 注射记录、保护期倒计时、保护状态显示 |

### 4.3 医生端

| 页面 | 功能说明 |
|------|---------|
| 👨‍⚕️ `doctor-messages/doctor_dashboard.html` | 医生留言工作台 — 查看所有留言、回复、搜索患者、主动留言 |
| 👨‍⚕️ `doctor-messages/doctor_login.html` | 医生留言端登录页 |
| ⚙️ `doctor-management/doctor.html` | 医生管理面板 — 患者管理、注射记录、风险监测、出血报告 |
| 🔑 `doctor-management/login.html` | 医生管理后台统一登录入口 |

### 4.4 管理员端

| 页面 | 功能说明 |
|------|---------|
| 🛡️ `admin-panel/admin_dashboard.html` | 超级管理员后台 — 用户管理、医生管理、留言管理、系统日志、邀请注册 |
| 🛡️ `admin-panel/admin_login.html` | 管理员登录页 |
| 📩 `admin-panel/doctor_invite_register.html` | 医生邀请注册页 — 通过一次性token链接注册 |

### 4.5 微信小程序端

| 模块 | 说明 |
|------|------|
| 📱 `miniprogram/` | 微信小程序端（原生开发），复用相同后端API |

### 4.6 uni-app跨平台应用

| 项目 | 说明 |
|------|------|
| 🎯 `uni-ai-chat/` | 基于uni-app的血友病AI助手应用 — 一套代码支持微信小程序、H5、原生App |
| 🏥 `uni-app-new/` | 完整的血友病管理系统uni-app前端 — AI聊天、仪表板、注射记录、留言、手术监测、靶关节管理等完整功能模块 |

### 4.7 工具与辅助页面

| 页面 | 说明 |
|------|------|
| ⏱️ `half-life-calculator/half_life_mobile.html` | 药代动力学计算器 — 因子半衰期计算、利用率分析、多次注射模拟 |
| 📄 `site/index.html` | Vue 3 门户首页 |
| ℹ️ `site/about.html` | 项目介绍页 |
| 🔒 `site/disclosure.html` | 隐私政策与利益披露 |

### 4.8 公共资源

| 文件 | 用途 |
|------|------|
| `common/auth.js` | 认证工具 — Token管理、登录状态检测、权限检查 |
| `common/network-optimizer.js` | 网络优化 — 请求队列、重试机制、离线缓存 |
| `common/resource-optimizer.js` | 资源优化 — CDN缓存、慢网检测、关键CSS加载 |
| `common/wx-h5-adapter.js` | 小程序适配层 — wx.request ↔ fetch 桥接 |
| `assets/fontawesome/` | Font Awesome 图标库 |
| `assets/vue-site-dark.css` | Vue门户站点暗色主题 |
| `assets/vue-site-runtime.js` | Vue门户运行时 |
| `assets/*.woff2 / *.ttf` | 中文字体资源 |

---

## 5. 核心业务流程

### 5.1 患者注册与登录流程

```
患者填写信息
     ↓
POST /injection-activity/api/patient_register.php  {phone, password, name, gender, age, hemophilia_type...}
     ↓
服务端：密码hash → 写入 patients 表(id=phone为主键)
     ↓
POST /api/patient_login.php  {phone, password}
     ↓
验证通过 → 返回 {success:true, data:{patient信息}}
     ↓
前端存储登录状态到 localStorage/sessionStorage
```

### 5.2 注射记录 → 活性预测流程

```
患者录入注射记录
     ↓
POST /api/add_injection_record  {phone, factor_type, injection_dosage, injection_time, injection_site}
     ↓
写入 injection_records 表
     ↓
系统根据因子类型 + 剂量 + 体重 计算峰值活性
     ↓
应用半衰期衰减模型 → 生成活性曲线数据
     ↓
写入/更新 patient_activity 表
     ↓
前端 activity_mobile.html 绘制活性动态图表
     ↓
如为"出血后治疗"：
  ├─ 自动生成低风险出血事件报告 (bleeding_report)
  └─ 自动触发出血后风险分析 (bleeding_risk_analysis)
       ├─ 30天内出血>4次 → 疑似抑制物风险预警
       └─ 180天同部位出血≥3次 → 自动靶关节记录+预警
```

### 5.3 手术监测完整流程（含OCR）

```
┌─────────────────────────────────────────┐
│ 方式A：手动录入                          │
│  填写表单 → POST create_surgery_case     │
│  (surgery_type, date, hospital...)       │
└──────────────┬──────────────────────────┘
               │
┌──────────────▼──────────────────────────┐
│ 方式B：OCR识别                            │
│  上传手术记录照片                         │
│    ↓                                     │
│  POST /api/ocr_surgery.php {image}       │
│    ↓                                     │
│  AI/OCR引擎提取结构化数据                  │
│  (手术名称、日期、医院、医生...)           │
│    ↓                                     │
│  用户确认/修正 → 补充疼痛等级、术后感受     │
│    ↓                                     │
│  POST create_surgery_case                │
│  (source_type='ocr', ocr_text='...')     │
└──────────────┬──────────────────────────┘
               │
       ┌───────▼────────┐
       │  后端处理       │
       │  1.写入 surgery_monitoring 表      │
       │  2.计算 high_risk_until             │
       │     (默认手术后72小时高危期)         │
       │  3.生成 HTML 报告文件               │
       │  4.写入 uploads/reports/            │
       └───────┬────────┘
               │
       ┌───────▼────────┐
       │  返回数据       │
       │  {              │
       │    surgery_case_id,                │
       │    high_risk_until,                │
       │    html_link,                     │
       │    pain_level,                    │
       │    post_op_feeling,               │
       │    record_type,                   │
       │    source_type                    │
       │  }              │
       └────────────────┘

后续操作：
├─ update_surgery_case / surgery_edit_api.php → 补充/修改更多手术字段
├─ close_surgery_monitoring → 提前结束监测窗口
└─ delete_surgery_case     → 删除记录
```

### 5.4 留言与回复流程

```
患者                    系统                    医生
 |                      |                       |
 |-- submit_message --->|                       |
 |   {content,department|                       |
 |    ,antibody,images} |                       |
 |                      |-- 写入 patient_messages|
 |                      |   status='pending'     |
 |                      |                       |
 |                      |<-- doctor_login -------|
 |                      |                       |
 |                      |-- get_messages ------->|
 |                      |   (含未回复列表)       |
 |                      |<----------------------|
 |                      |                       |
 |                      |<-- reply_message ------|
 |                      |   {msg_id,content}    |
 |                      |-- 写入 doctor_replies |
 |                      |-- 更新 msg.status     |
 |                      |   = 'replied'          |
 |<-- get_patient_msgs |                       |
 |   (含新回复)         |                       |
 |                      |                       |
 |-- retract_message ->|(可选撤回)              |
 |                      |   status='withdrawn'   |
 |                      |                       |
 |                      |<-- send_doctor_message |  🆕 医生主动留言
 |                      |   {patient_id,content}|
 |                      |-- 写入 patient_messages|
 |                      |   (医生发起的留言)     |
```

### 5.5 AI 助手对话流程

```
用户打开 AI 助手页面 (hemophilia-ai/index.html)
     ↓
页面加载快捷提示词气泡：
├─ "我想记录一下注射记录"
├─ "我遇到问题啦，想要给医生留言"
├─ "我想上传手术记录"
└─ "需要记录为靶关节"
     ↓
用户点击气泡 或 手动输入消息 或 语音输入
     ↓
sendQuick(prompt) → 填入输入框 → 自动发送
     ↓
POST /api/send_ai_message_stream.php  (fetch + ReadableStream)
     ↓
后端 ai_chat.php 处理：
1. 构建系统Prompt（含血友病领域知识 + 内科指南）
2. 拼接对话历史（conversation_id）
3. 调用 LLM API（流式）
4. 逐token 通过 SSE 返回
     ↓
AI Agent 功能（自动识别意图）：
├─ 注射记录 → 调用 ai_add_injection_record.php
├─ 留言 → 跳转留言页面
├─ 手术记录 → 跳转手术监测页面
└─ 靶关节 → 跳转靶关节页面
     ↓
前端实时渲染打字机效果
     ↓
对话完成 → type:"done" → 存储 conversation_id
```

### 5.6 DICOM 影像上传与查看流程

```
1. 上传影像（多文件/文件夹）
   POST /patient-messages/api/upload_dicom.php
   FormData: {patient_id, files[], folder_name, notes, relative_paths[], batch_id}
   ← 返回 batch_id, uploaded_count, total_size

2. 查看影像列表
   GET /patient-messages/api/get_patient_dicom.php?patient_id=xxx
   ← 返回 按批次分组的上传记录

3. 预览影像
   GET /api/dicom_preview.php?id=image_id
   ← 返回 DICOM 元数据 + 缩略图

4. Web查看器
   打开 medical-imaging/index.html?image_id=xxx
   ← 加载 dicom-viewer.js 解码渲染

5. 下载原文件
   GET /api/dicom_download.php?id=image_id
   ← 返回 .dcm 二进制文件流

6. 删除批次
   POST /patient-messages/api/delete_dicom.php
   {patient_id, dicom_batch_id}
   ← 逻辑删除（status='deleted'）
```

### 5.7 马塔西单抗保护期监测流程

```
患者录入马塔西单抗注射记录
     ↓
POST /marstacimab-monitor/api/save_marstacimab.php
{patient_id, drug_spec_mg, injection_time, notes}
     ↓
写入 marstacimab_records 表
     ↓
系统自动计算保护期（168小时 = 7天）
     ↓
is_protected = (injection_time + 168h > now())
     ↓
前端显示：
├─ 保护状态卡片（渐变紫色背景）
├─ 保护期倒计时
├─ 历史注射记录列表
└─ 编辑/删除操作
```

### 5.8 出血后风险自动分析流程

```
患者录入"出血后治疗"注射记录
     ↓
自动触发出血后风险分析
POST /doctor-management/api/bleeding_risk_analysis.php?action=analyze
{patient_id, injection_record_id}
     ↓
┌─────────────────────────────────────────────┐
│ 1. 抑制物风险评估                             │
│    查询30天内"出血后治疗"记录数                 │
│    IF count > 4:                             │
│      → 生成 suspected_inhibitor_risk 预警    │
│      → 写入 risk_alerts 表                    │
├─────────────────────────────────────────────┤
│ 2. 靶关节风险评估                             │
│    查询180天内同一部位出血次数                  │
│    IF count ≥ 3:                             │
│      → 自动提交靶关节记录                      │
│      → 写入 target_joint_records 表           │
│      → 生成 target_joint_risk 预警            │
│      → 写入 risk_alerts 表                    │
├─────────────────────────────────────────────┤
│ 3. 生成低风险出血事件报告                      │
│    → 调用 bleeding_report.php?action=generate│
│    → 生成 HTML 报告                           │
│    → 写入 bleeding_event_reports 表           │
└─────────────────────────────────────────────┘
```

---

## 6. 部署指南

### 6.1 环境要求

| 组件 | 最低要求 | 推荐 |
|------|---------|------|
| PHP | 7.4 | 8.1+ |
| MySQL | 5.7 | 8.0+ |
| Nginx | 1.18 | 1.24+ |
| PHP扩展 | pdo, pdo_mysql, json, mbstring, gd | + opcache, redis |

### 6.2 Nginx 配置要点

参考 `nginx/nginx.conf`，核心配置：

```nginx
http {
    # PHP-FPM upstream 连接池（端口 9010，复用连接）
    upstream php_fpm {
        server 127.0.0.1:9010;
        keepalive 32;
    }

    # FastCGI 缓存配置（100MB内存，1GB磁盘）
    fastcgi_cache_path /tmp/fastcgi_cache levels=1:2 
        keys_zone=fastcgi_cache:100m inactive=60m max_size=1g;

    # 缓存跳过规则：POST请求、带参数请求、API路径、含session cookie
    set $skip_cache 0;
    if ($request_method = POST) { set $skip_cache 1; }
    if ($query_string != "") { set $skip_cache 1; }
    if ($request_uri ~* "/api/") { set $skip_cache 1; }
    if ($http_cookie ~* "session") { set $skip_cache 1; }

    server {
        listen 80;
        root D:/EServer-data/www/localhost/;
        index index.html index.htm index.php;

        # 手术监测页301重定向到v2
        location = /injection-activity/surgery_monitor.html {
            return 301 /injection-activity/surgery_monitor_v2.html;
        }

        # 静态资源长期缓存（30天）
        location ~* \.(jpg|jpeg|png|gif|ico|css|js|svg|woff|woff2|ttf|eot)$ {
            expires 30d;
            add_header Cache-Control "public, immutable";
        }

        # HTML文件短期缓存（1小时）
        location ~* \.(html|htm)$ {
            expires 1h;
            add_header Cache-Control "public";
        }

        # PHP FastCGI处理（含缓存和连接池）
        location ~ \.php$ {
            fastcgi_pass php_fpm;
            fastcgi_keep_conn on;
            fastcgi_cache fastcgi_cache;
            fastcgi_cache_valid 200 60s;
            fastcgi_cache_bypass $skip_cache;
            fastcgi_no_cache $skip_cache;
            add_header X-Cache-Status $upstream_cache_status;
        }
    }
}
```

**关键优化点：**
- **PHP-FPM连接池**：`keepalive 32` 复用后端连接，减少TCP握手开销
- **FastCGI缓存**：非API的PHP页面缓存60秒，API和POST请求跳过缓存
- **客户端缓存**：静态资源 30天 (immutable)，HTML 1小时
- **上传限制**：`client_max_body_size 100m` 支持DICOM大文件上传
- **性能调优**：`epoll`、`multi_accept`、`open_file_cache` 等内核级优化
- **Gzip压缩**：6级压缩，覆盖HTML/CSS/JS/JSON/XML等文本类型

### 6.3 安装步骤

1. **导入数据库**：
   ```bash
   mysql -u root -p hemophilia_db < SQL/hemophilia_db.sql
   ```

2. **配置数据库连接**：
   编辑 `api/includes/config.php`，设置 host/user/password/dbname

3. **配置目录权限**：
   - `uploads/` — 可写（上传文件存储）
   - `uploads/dicom/` — 可写（DICOM文件）
   - `uploads/reports/` — 可写（生成的报告）
   - `uploads/ocr_temp/` — 可写（OCR临时文件）
   - `uploads/messages/` — 可写（留言附件图片）
   - `cache/` — 可写（查询缓存）

4. **启动服务**：Nginx + PHP-FPM

5. **访问**：`http://localhost`

### 6.4 目录安全

| 目录 | 访问控制 | 说明 |
|------|---------|------|
| `uploads/` | 禁止直接HTTP访问 | 仅通过API提供下载 |
| `api/includes/` | 禁止直接访问 | 包含敏感配置 |
| `SQL/` | 生产环境应移除 | 仅开发用 |
| `nginx/` | 禁止直接访问 | 配置文件 |
| `cache/` | 禁止直接访问 | 查询缓存 |
| `patient-messages/uploads/` | 禁止直接访问 | 留言图片附件 |
| `medical-imaging/uploads/` | 禁止直接访问 | DICOM临时文件 |

---

*🩸 血友病管理系统 (Hemophilia Management System) — 技术文档 v3.3*

*最后更新: 2026-05-17 | 基于项目最新代码自动生成*
