/**
 * Lucide 图标安全渲染器。
 * 本地 Lucide 资源不可用或动态 DOM 晚于初始化时，使用内置 SVG 降级，
 * 避免页面出现空白图标占位。
 */
(function () {
    'use strict';

    var paths = {
        'bot': '<path d="M12 8V4H8"/><rect width="16" height="12" x="4" y="8" rx="2"/><path d="M2 14h2M20 14h2M9 13v2M15 13v2"/>',
        'square-pen': '<path d="M12 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.4 2.6a2.1 2.1 0 0 1 3 3L12 15l-4 1 1-4Z"/>',
        'panel-left': '<rect width="18" height="18" x="3" y="3" rx="2"/><path d="M9 3v18"/>',
        'activity': '<path d="M22 12h-4l-3 9L9 3l-3 9H2"/>',
        'syringe': '<path d="m18 2 4 4M17 7l3-3M19 9 2-2M3.5 20.5l6-6M2 22l1.5-1.5M14 4l6 6-8.5 8.5a2.1 2.1 0 0 1-3 0l-3-3a2.1 2.1 0 0 1 0-3Z"/><path d="m9 11 4 4"/>',
        'message-square': '<path d="M21 15a4 4 0 0 1-4 4H7l-4 3V7a4 4 0 0 1 4-4h10a4 4 0 0 1 4 4Z"/>',
        'hospital': '<path d="M12 6v4M10 8h4M4 21V5a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v16M16 9h2a2 2 0 0 1 2 2v10M8 21v-4h4v4M8 13h.01M12 13h.01"/>',
        'bone': '<path d="M17 10c1.5 0 2.7-1.2 2.7-2.7 0-.3-.1-.7-.2-1A2.8 2.8 0 1 0 15 3l-6 6a2.8 2.8 0 0 0-3.3 4.5A2.8 2.8 0 1 0 9 18l6-6c.5-.5 1.2-1 2-2Z"/>',
        'stethoscope': '<path d="M11 2v2M5 2v2M6 3H4v5a4 4 0 0 0 8 0V3h-2M8 12v3a5 5 0 0 0 10 0v-1"/><circle cx="18" cy="11" r="2"/>',
        'user-circle': '<circle cx="12" cy="12" r="10"/><circle cx="12" cy="9" r="3"/><path d="M6.2 18a6 6 0 0 1 11.6 0"/>',
        'pencil': '<path d="M21.2 5.8 18.2 2.8a2 2 0 0 0-2.8 0L4 14.2 3 21l6.8-1 11.4-11.4a2 2 0 0 0 0-2.8Z"/><path d="m14 5 5 5"/>',
        'trash-2': '<path d="M3 6h18M8 6V4h8v2M19 6l-1 15H6L5 6M10 11v6M14 11v6"/>'
    };

    function fallback(root) {
        var scope = root && root.querySelectorAll ? root : document;
        scope.querySelectorAll('i[data-lucide]').forEach(function (node) {
            var name = node.getAttribute('data-lucide');
            var body = paths[name];
            if (!body) return;
            var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            svg.setAttribute('viewBox', '0 0 24 24');
            svg.setAttribute('fill', 'none');
            svg.setAttribute('stroke', 'currentColor');
            svg.setAttribute('stroke-width', '2');
            svg.setAttribute('stroke-linecap', 'round');
            svg.setAttribute('stroke-linejoin', 'round');
            svg.setAttribute('aria-hidden', 'true');
            svg.setAttribute('class', 'lucide lucide-' + name + ' app-icon-fallback');
            svg.innerHTML = body;
            node.replaceWith(svg);
        });
    }

    function render(root) {
        if (window.lucide && typeof window.lucide.createIcons === 'function') {
            try {
                window.lucide.createIcons({ attrs: { 'aria-hidden': 'true' } });
            } catch (error) {
                fallback(root);
                return;
            }
        }
        fallback(root);
    }

    var queued = false;
    function queueRender() {
        if (queued) return;
        queued = true;
        requestAnimationFrame(function () {
            queued = false;
            render(document);
        });
    }

    window.renderAppIcons = render;
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', queueRender, { once: true });
    } else {
        queueRender();
    }

    new MutationObserver(queueRender).observe(document.documentElement, {
        childList: true,
        subtree: true
    });
})();
