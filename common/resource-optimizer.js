/**
 * 资源优化加载器
 * 减少CDN请求,提高内网穿透场景下的加载速度
 */

(function() {
    'use strict';
    
    const ResourceOptimizer = {
        // 本地缓存的CDN资源
        localCache: {
            tailwindcss: null,
            fontAwesome: null,
            googleFonts: null
        },
        
        /**
         * 初始化资源加载
         */
        init: function() {
            // 检测网络状况
            const connection = navigator.connection || navigator.mozConnection || navigator.webkitConnection;
            const isSlowNetwork = connection && (connection.effectiveType === '2g' || connection.effectiveType === 'slow-2g');
            
            if (isSlowNetwork) {
                console.log('检测到慢速网络,启用资源优化模式');
                this.loadCriticalCSS();
            }
            
            // 预加载关键资源
            this.preloadCriticalResources();
            
            // 延迟加载非关键资源
            this.deferNonCriticalResources();
        },
        
        /**
         * 加载关键CSS(内联到页面)
         */
        loadCriticalCSS: function() {
            const criticalCSS = `
                /* 关键CSS - 确保首屏正常显示 */
                * { margin: 0; padding: 0; box-sizing: border-box; }
                body { font-family: 'Microsoft YaHei', sans-serif; line-height: 1.6; }
                .bg-gradient-main { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); }
                .module-card { background: rgba(255, 255, 255, 0.95); border-radius: 16px; padding: 32px; }
                .card-hover { transition: all 0.3s ease; }
                .card-hover:hover { transform: translateY(-5px); box-shadow: 0 20px 40px rgba(0,0,0,0.15); }
                .btn-patient { background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%); color: white; padding: 16px; border-radius: 12px; text-align: center; font-weight: 600; }
                .btn-doctor { background: linear-gradient(135deg, #4facfe 0%, #00f2fe 100%); color: white; padding: 16px; border-radius: 12px; text-align: center; font-weight: 600; }
                .grid { display: grid; gap: 32px; }
                .md\\:grid-cols-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
                .fade-in { animation: fadeIn 0.8s ease-out; }
                @keyframes fadeIn { from { opacity: 0; transform: translateY(20px); } to { opacity: 1; transform: translateY(0); } }
            `;
            
            const style = document.createElement('style');
            style.textContent = criticalCSS;
            document.head.appendChild(style);
        },
        
        /**
         * 预加载关键资源
         */
        preloadCriticalResources: function() {
            const criticalResources = [
                { href: '/common/auth.js', as: 'script' },
                { href: '/assets/fontawesome/css/all.min.css', as: 'style' }
            ];
            
            criticalResources.forEach(resource => {
                const link = document.createElement('link');
                link.rel = 'preload';
                link.href = resource.href;
                link.as = resource.as;
                if (resource.as === 'style') {
                    link.onload = function() {
                        this.rel = 'stylesheet';
                    };
                }
                document.head.appendChild(link);
            });
        },
        
        /**
         * 延迟加载非关键资源
         */
        deferNonCriticalResources: function() {
            // 延迟加载 Tailwind CSS
            setTimeout(() => {
                this.loadTailwindCSS();
            }, 1000);
            
            // 延迟加载 Google Fonts
            setTimeout(() => {
                this.loadGoogleFonts();
            }, 2000);
        },
        
        /**
         * 加载 Tailwind CSS
         */
        loadTailwindCSS: function() {
            const script = document.createElement('script');
            script.src = '/assets/vendor/tailwind/tailwindcdn.js';
            script.defer = true;
            document.head.appendChild(script);
        },
        
        /**
         * 加载 Google Fonts
         */
        loadGoogleFonts: function() {
            // Use system fonts in tunnel mode to avoid delaying first paint on external font hosts.
        },
        
        /**
         * 图片懒加载
         */
        lazyLoadImages: function() {
            if ('IntersectionObserver' in window) {
                const imageObserver = new IntersectionObserver((entries, observer) => {
                    entries.forEach(entry => {
                        if (entry.isIntersecting) {
                            const img = entry.target;
                            img.src = img.dataset.src;
                            img.classList.remove('lazy');
                            imageObserver.unobserve(img);
                        }
                    });
                });
                
                document.querySelectorAll('img[data-src]').forEach(img => {
                    imageObserver.observe(img);
                });
            }
        },
        
        /**
         * 防抖函数(减少高频触发)
         */
        debounce: function(func, wait) {
            let timeout;
            return function executedFunction(...args) {
                const later = () => {
                    clearTimeout(timeout);
                    func(...args);
                };
                clearTimeout(timeout);
                timeout = setTimeout(later, wait);
            };
        },
        
        /**
         * 节流函数(限制执行频率)
         */
        throttle: function(func, limit) {
            let inThrottle;
            return function() {
                const args = arguments;
                const context = this;
                if (!inThrottle) {
                    func.apply(context, args);
                    inThrottle = true;
                    setTimeout(() => inThrottle = false, limit);
                }
            };
        }
    };
    
    // 自动初始化
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => ResourceOptimizer.init());
    } else {
        ResourceOptimizer.init();
    }
    
    // 暴露到全局
    window.ResourceOptimizer = ResourceOptimizer;
})();
