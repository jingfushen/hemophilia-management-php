(function () {
    'use strict';

    function yearText() {
        return String(new Date().getFullYear());
    }

    var navLinks = [
        { key: 'home', label: '首页', href: 'index.html', icon: 'house' },
        { key: 'about', label: '项目介绍', href: 'indexdetail.html?theme=20260809classical1', icon: 'circle-help' },
        { key: 'docs', label: '技术文档', href: '../docs.html', icon: 'book-open' },
        { key: 'disclosure', label: '利益披露', href: 'indexdetail.html?theme=20260809classical1#section-disclosure', icon: 'scale' }
    ];

    var pageStore = {
        home: {
            key: 'home',
            template: '../assets/templates/site-home.html',
            badge: '公益医疗辅助平台',
            title: '让疾病管理更清晰，<span class="accent">让照护更有连续性</span>',
            subtitle: '围绕患者日常管理与医生临床协作重构入口体验，减少操作路径，核心模块一屏可达。',
            pills: ['非营利公益', '患者端 + 医生端', '移动端优先', '可持续扩展'],
            patientModule: {
                title: '患者模块',
                sub: 'PATIENT WORKSPACE',
                desc: '按“日常使用顺序”组织功能，从记录、监测到沟通形成闭环。',
                enterHref: '../patient-profile/profile_mobile.html',
                registerHref: '../injection-activity/info.html',
                features: [
                    { icon: 'contact-round', name: '个人资料', hint: '基础信息维护', href: '../patient-profile/profile_mobile.html' },
                    { icon: 'chart-no-axes-combined', name: '活性动态', hint: '注射记录与趋势', href: '../injection-activity/activity_mobile.html' },
                    { icon: 'messages-square', name: '医生留言', hint: '快速沟通', href: '../patient-messages/patient_dashboard.html' },
                    { icon: 'bot', name: 'AI 健康助手', hint: '智能问答引导', href: '../hemophilia-ai/index.html' },
                    { icon: 'hospital', name: '手术监测', hint: '术后监测', href: '../injection-activity/surgery_monitor_v2.html?v=20260406_9' },
                    { icon: 'bone', name: '靶关节管理', hint: '长期管理', href: '../injection-activity/target_joint.html' }
                ]
            },
            doctorModule: {
                title: '医生模块',
                sub: 'DOCTOR WORKSPACE',
                desc: '聚焦患者全局视图、风险处置与回复效率，支持临床协同。',
                enterHref: '../doctor-management/doctor.html',
                features: [
                    { icon: 'users-round', name: '患者管理', hint: '患者视图与详情', href: '../doctor-management/doctor.html' },
                    { icon: 'mail', name: '留言处理', hint: '待回复队列', href: '../doctor-messages/doctor_login.html' },
                    { icon: 'calculator', name: '半衰期计算器', hint: '辅助判断', href: '../half-life-calculator/half_life_mobile.html' },
                    { icon: 'scan-line', name: '医学影像', hint: 'DICOM 浏览', href: '../medical-imaging/index.html' }
                ]
            },
            stats: [
                { label: '功能域', value: '10+' },
                { label: 'API 接口', value: '40+' },
                { label: '业务角色', value: '3' },
                { label: '终端形态', value: '多端' }
            ],
            infoCards: [
                {
                    title: '项目定位',
                    text: '非营利、面向真实临床与患者场景，优先保证可达性与操作清晰。',
                    linkText: '查看项目介绍',
                    linkHref: 'indexdetail.html?theme=20260809classical1'
                },
                {
                    title: '技术文档',
                    text: '包含架构、接口、数据库与部署说明，便于协作开发与运维。',
                    linkText: '打开技术文档',
                    linkHref: '../docs.html'
                },
                {
                    title: '利益相关披露',
                    text: '公开平台立场、合作边界与免责说明，确保对外信息透明。',
                    linkText: '查看披露信息',
                    linkHref: 'indexdetail.html?theme=20260809classical1#section-disclosure'
                }
            ]
        },

        about: {
            key: 'about',
            template: '../assets/templates/site-about.html',
            badge: '项目介绍',
            title: '技术服务临床，流程服务患者',
            subtitle: '以“就医前准备、日常监测、医患沟通、风险干预”为主线，为血友病患者与医生提供统一的健康管理入口。',
            pills: ['统一信息入口', '低学习成本', '跨角色协同', '追踪与复盘'],
            milestones: [
                { title: '患者端', text: '注射记录追踪、因子活性预测、AI 健康助手、手术与靶关节监测、DICOM 医学影像管理。' },
                { title: '医生端', text: '患者全景视图、留言处理、风险预警与出血报告、AI 辅助决策、数据导出。' },
                { title: '平台能力', text: '马塔西单抗保护期管理、半衰期计算器、OCR 手术记录识别、微信小程序接入。' }
            ],
            capabilityGroups: [
                {
                    title: '患者端能力',
                    items: ['注射记录与活性趋势', 'AI 助手实时问答', '手术监测与靶关节', 'DICOM 医学影像上传与查看', '马塔西单抗保护期倒计时']
                },
                {
                    title: '医生端能力',
                    items: ['患者全景视图与记录管理', '留言处理与主动触达', '风险监测与出血事件分析', 'AI 辅助临床决策', '医学影像在线调阅']
                },
                {
                    title: '工程能力',
                    items: ['模块化页面架构', '统一 API 入口与代理层', 'SSE 流式 AI 对话', '移动端优先响应式布局', '微信小程序适配']
                }
            ],
            team: [
                { role: '血液内科', name: '蔡力生 副主任医师', org: '深圳市第二人民医院' },
                { role: '关节与运动医学科', name: '吴尧平 顾问医生 / 主任医师', org: '香港大学深圳医院' },
                { role: '创伤骨科', name: '蒋桂勇 副主任医师', org: '南方医科大学南方医院' }
            ],
            udhr: {
                title: '世界人权宣言 · 第二十五条',
                quote: '人人有权享受为维持他本人和家属的健康和福利所需的生活水准，包括食物、衣着、住房、医疗和必要的社会服务。',
                source: '《世界人权宣言》（Universal Declaration of Human Rights）第二十五条，联合国大会 1948 年 12 月 10 日通过',
                note: '医疗可及性不是特权，而是基本人权。本平台秉持这一信念，致力于降低血友病患者获取健康管理工具的门槛。'
            },
            quote: '技术不该制造门槛，而应降低门槛。医疗信息的可及性，应服务每一位需要帮助的人。'
        },

        disclosure: {
            key: 'disclosure',
            template: '../assets/templates/site-disclosure.html',
            badge: '利益相关披露',
            title: '公开、透明、可追溯',
            subtitle: '对平台性质、合作边界与责任声明进行明确说明，保障各方预期一致。',
            pills: ['无商业赞助', '公益定位', '信息透明', '责任边界清晰'],
            sections: [
                {
                    title: '开发者与定位',
                    icon: 'user-round',
                    paragraphs: [
                        '平台由沈惊覆发起并持续维护，定位为非营利性医疗辅助系统。',
                        '系统目标是帮助患者与医生提升沟通效率与信息可及性。'
                    ]
                },
                {
                    title: '医学支持',
                    icon: 'hospital',
                    paragraphs: [
                        '医学内容由临床医生提供专业指导，确保建议方向符合医学常识。',
                        '平台不替代线下诊疗，任何紧急情况请优先联系医院。'
                    ]
                },
                {
                    title: '利益与赞助声明',
                    icon: 'shield-check',
                    paragraphs: [
                        '当前无商业赞助与广告投放，不向医生和患者收取使用费用。',
                        '如未来涉及资助，将在页面中持续更新并披露来源与用途。'
                    ]
                },
                {
                    title: '责任边界',
                    icon: 'landmark',
                    paragraphs: [
                        '平台输出用于健康管理辅助，不构成医疗诊断或处方建议。',
                        '用户应结合专业医生意见进行决策，并妥善管理个人账户与数据。'
                    ]
                }
            ]
        }
    };

    function fetchTemplate(path) {
        return fetch(path, { cache: 'no-store' }).then(function (response) {
            if (!response.ok) {
                throw new Error('模板加载失败: ' + path + ' (' + response.status + ')');
            }
            return response.text();
        });
    }

    function renderError(message) {
        var app = document.getElementById('app');
        if (!app) return;
        app.innerHTML = '<div class="loading-shell">' + String(message || '页面加载失败') + '</div>';
    }

    function refreshIcons() {
        if (!window.lucide || typeof window.lucide.createIcons !== 'function') {
            return;
        }

        window.requestAnimationFrame(function () {
            window.lucide.createIcons();
        });
    }

    window.mountSitePage = function (pageKey) {
        if (!window.Vue || typeof window.Vue.createApp !== 'function') {
            renderError('Vue 运行时未加载');
            return;
        }

        var page = pageStore[pageKey];
        if (!page) {
            renderError('未找到页面配置: ' + pageKey);
            return;
        }

        fetchTemplate(page.template)
            .then(function (templateText) {
                var app = window.Vue.createApp({
                    data: function () {
                        return {
                            page: page,
                            navLinks: navLinks,
                            footerYear: yearText()
                        };
                    },
                    methods: {
                        isActive: function (key) {
                            return key === this.page.key;
                        }
                    },
                    template: templateText
                });

                app.mount('#app');
                refreshIcons();
            })
            .catch(function (error) {
                console.error(error);
                renderError('页面模板加载失败，请刷新重试');
            });
    };
})();
