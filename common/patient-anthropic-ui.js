(function () {
    'use strict';

    var framePending = false;

    function hasPendingIcons(root) {
        if (!root || root.nodeType !== 1) return false;
        if (root.matches && root.matches('[data-lucide]:not(svg)')) return true;
        return !!(root.querySelector && root.querySelector('[data-lucide]:not(svg)'));
    }

    var iconLabels = {
        'arrow-left': '返回',
        'chevron-left': '上一页',
        'chevron-right': '下一页',
        'edit': '编辑',
        'edit-2': '编辑',
        'pencil': '编辑',
        'pen': '编辑',
        'trash': '删除',
        'trash-2': '删除',
        'x': '关闭',
        'x-circle': '关闭',
        'menu': '打开菜单',
        'more-horizontal': '更多操作',
        'more-vertical': '更多操作',
        'eye': '查看',
        'download': '下载',
        'rotate-ccw': '重置'
    };

    function labelIconControls() {
        var controls = document.querySelectorAll('button, a');

        for (var i = 0; i < controls.length; i += 1) {
            var control = controls[i];
            if (control.hasAttribute('aria-label') || control.hasAttribute('title')) continue;
            if (control.textContent.replace(/\s+/g, '').length > 0) continue;

            var icon = control.querySelector('[data-lucide]');
            if (!icon) continue;

            var label = iconLabels[icon.getAttribute('data-lucide')];
            if (!label) continue;

            control.setAttribute('aria-label', label);
            control.setAttribute('title', label);
        }
    }

    var pageHeaders = {
        'my-messages': {
            title: '消息记录',
            subtitle: '查看医生回复与历史留言',
            icon: 'message-square',
            container: '.main-container'
        },
        'profile': {
            title: '个人资料',
            subtitle: '管理个人信息与健康档案',
            icon: 'circle-user-round',
            container: '.mobile-container'
        },
        'activity': {
            title: '注射记录',
            subtitle: '记录注射并查看活性预测',
            icon: 'syringe',
            container: '.mobile-container'
        },
        'joint': {
            title: '靶关节 / 假瘤管理',
            subtitle: '记录出血部位与治疗随访',
            icon: 'bone',
            container: '.mobile-container'
        }
    };

    function ensurePageHeader() {
        var page = document.documentElement.getAttribute('data-patient-page');
        var config = pageHeaders[page];
        if (!config) return;
        if (document.querySelector('.ed-mobile-topbar')) return;

        var container = document.querySelector(config.container);
        if (!container) return;

        if (window.location.search.indexOf('embed=1') > -1) {
            document.documentElement.classList.add('embed-mode');
        }

        var header = document.createElement('header');
        header.className = 'ed-mobile-topbar';
        header.setAttribute('role', 'banner');

        var icon = document.createElement('span');
        icon.className = 'ed-mobile-topbar-icon';
        var iconNode = document.createElement('i');
        iconNode.setAttribute('data-lucide', config.icon);
        icon.appendChild(iconNode);

        var copy = document.createElement('div');
        copy.className = 'ed-mobile-topbar-copy';
        var title = document.createElement('h1');
        title.textContent = config.title;
        var subtitle = document.createElement('p');
        subtitle.textContent = config.subtitle;
        copy.appendChild(title);
        copy.appendChild(subtitle);

        header.appendChild(icon);
        header.appendChild(copy);
        container.insertBefore(header, container.firstChild);
    }

    function renderIcons() {
        framePending = false;
        if (window.lucide && typeof window.lucide.createIcons === 'function'
            && document.querySelector('[data-lucide]:not(svg)')) {
            try {
                window.lucide.createIcons();
            } catch (error) {
                console.warn('[Patient UI] Icon refresh skipped:', error);
            }
        }

        labelIconControls();
    }

    function queueIconRefresh() {
        if (framePending) return;
        framePending = true;
        window.requestAnimationFrame(renderIcons);
    }

    function start() {
        ensurePageHeader();
        queueIconRefresh();

        var observer = new MutationObserver(function (mutations) {
            for (var i = 0; i < mutations.length; i += 1) {
                var added = mutations[i].addedNodes;
                for (var j = 0; j < added.length; j += 1) {
                    if (hasPendingIcons(added[j])
                        || (added[j].querySelector && added[j].querySelector('[data-lucide]'))) {
                        queueIconRefresh();
                        return;
                    }
                }
            }
        });

        observer.observe(document.body, {
            childList: true,
            subtree: true
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start, { once: true });
    } else {
        start();
    }

    window.addEventListener('pageshow', queueIconRefresh);
    window.PatientAnthropicUI = {
        refreshIcons: queueIconRefresh
    };
})();
