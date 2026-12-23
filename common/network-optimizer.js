/**
 * 内网穿透性能优化核心脚本
 * 包含：资源预加载、懒加载、缓存管理、网络优化
 */

(function() {
    'use strict';

    const NetworkOptimizer = {
        // 配置项
        config: {
            // CDN 预加载列表
            preloadResources: [
                { href: '/common/auth.js', as: 'script' },
                { href: '/assets/fontawesome/css/all.min.css', as: 'style' }
            ],

            // 懒加载配置
            lazyLoad: {
                imageThreshold: 100, // 图片阈值（像素）
                enableNativeLazy: true // 启用原生懒加载
            },

            // 缓存策略
            cacheStrategy: {
                localStoragePrefix: 'nh_cache_',
                sessionStoragePrefix: 'nh_session_',
                defaultTTL: 3600000 // 默认1小时
            },

            // 网络优化
            networkOptimization: {
                enableFetchCache: true, // 启用 Fetch 缓存
                enableServiceWorker: false, // 是否启用 Service Worker（需要额外配置）
                enableRequestDeduplication: true // 启用请求去重
            }
        },

        // 请求去重队列
        pendingRequests: new Map(),

        /**
         * 初始化优化器
         */
        init: function() {
            console.log('[NetworkOptimizer] 初始化性能优化器');
            this.initPreload();
            this.initLazyLoading();
            this.initCacheManagement();
            this.initNetworkMonitoring();
            this.initResourceOptimization();
        },

        /**
         * 初始化资源预加载
         */
        initPreload: function() {
            const { preloadResources } = this.config;

            preloadResources.forEach(resource => {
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

            // DNS 预解析
            this.addDNSPrefetch([]);

            // 预连接关键域名
            this.addPreconnect([]);
        },

        /**
         * 添加 DNS 预解析
         */
        addDNSPrefetch: function(domains) {
            domains.forEach(domain => {
                const link = document.createElement('link');
                link.rel = 'dns-prefetch';
                link.href = domain;
                document.head.appendChild(link);
            });
        },

        /**
         * 添加预连接
         */
        addPreconnect: function(domains) {
            domains.forEach(domain => {
                const link = document.createElement('link');
                link.rel = 'preconnect';
                link.href = domain;
                link.crossOrigin = 'anonymous';
                document.head.appendChild(link);
            });
        },

        /**
         * 初始化懒加载
         */
        initLazyLoading: function() {
            const { lazyLoad } = this.config;
            const { imageThreshold, enableNativeLazy } = lazyLoad;

            // 优先使用原生懒加载
            if ('loading' in HTMLImageElement.prototype && enableNativeLazy) {
                this.setupNativeLazyLoading(imageThreshold);
            } else {
                this.setupIntersectionLazyLoading(imageThreshold);
            }

            // 懒加载 Iframe
            this.setupIframeLazyLoading();
        },

        /**
         * 原生懒加载支持
         */
        setupNativeLazyLoading: function(threshold) {
            const images = document.querySelectorAll('img[data-src]');
            images.forEach(img => {
                img.loading = 'lazy';
                if (img.dataset.src) {
                    img.src = img.dataset.src;
                    img.removeAttribute('data-src');
                }
            });
        },

        /**
         * IntersectionObserver 懒加载
         */
        setupIntersectionLazyLoading: function(threshold) {
            if (!('IntersectionObserver' in window)) {
                console.warn('[NetworkOptimizer] 不支持 IntersectionObserver');
                return;
            }

            const options = {
                rootMargin: `${threshold}px`,
                threshold: 0.01
            };

            const observer = new IntersectionObserver((entries) => {
                entries.forEach(entry => {
                    if (entry.isIntersecting) {
                        const img = entry.target;
                        if (img.dataset.src) {
                            img.src = img.dataset.src;
                            img.removeAttribute('data-src');
                            img.classList.remove('lazy');
                            observer.unobserve(img);
                        }
                    }
                });
            }, options);

            const images = document.querySelectorAll('img[data-src]');
            images.forEach(img => observer.observe(img));
        },

        /**
         * Iframe 懒加载
         */
        setupIframeLazyLoading: function() {
            const iframes = document.querySelectorAll('iframe[data-src]');
            const observer = new IntersectionObserver((entries) => {
                entries.forEach(entry => {
                    if (entry.isIntersecting) {
                        const iframe = entry.target;
                        if (iframe.dataset.src) {
                            iframe.src = iframe.dataset.src;
                            iframe.removeAttribute('data-src');
                            observer.unobserve(iframe);
                        }
                    }
                });
            }, { rootMargin: '100px' });

            iframes.forEach(iframe => observer.observe(iframe));
        },

        /**
         * 初始化缓存管理
         */
        initCacheManagement: function() {
            this.cleanExpiredCache();
            this.prefetchCriticalData();
        },

        /**
         * 清理过期缓存
         */
        cleanExpiredCache: function() {
            const { localStoragePrefix, sessionStoragePrefix, defaultTTL } = this.config.cacheStrategy;

            // 清理 localStorage
            for (let i = 0; i < localStorage.length; i++) {
                const key = localStorage.key(i);
                if (key.startsWith(localStoragePrefix)) {
                    try {
                        const data = JSON.parse(localStorage.getItem(key));
                        if (data.timestamp && Date.now() - data.timestamp > data.ttl) {
                            localStorage.removeItem(key);
                        }
                    } catch (e) {
                        // 忽略解析错误
                    }
                }
            }

            // 清理 sessionStorage
            for (let i = 0; i < sessionStorage.length; i++) {
                const key = sessionStorage.key(i);
                if (key.startsWith(sessionStoragePrefix)) {
                    sessionStorage.removeItem(key);
                }
            }
        },

        /**
         * 缓存数据
         */
        setCache: function(key, value, ttl = null) {
            const { localStoragePrefix, defaultTTL } = this.config.cacheStrategy;
            const cacheKey = localStoragePrefix + key;

            const cacheData = {
                value: value,
                timestamp: Date.now(),
                ttl: ttl || defaultTTL
            };

            try {
                localStorage.setItem(cacheKey, JSON.stringify(cacheData));
                return true;
            } catch (e) {
                console.warn('[NetworkOptimizer] 缓存写入失败:', e);
                return false;
            }
        },

        /**
         * 获取缓存
         */
        getCache: function(key) {
            const { localStoragePrefix } = this.config.cacheStrategy;
            const cacheKey = localStoragePrefix + key;

            try {
                const cached = localStorage.getItem(cacheKey);
                if (!cached) return null;

                const data = JSON.parse(cached);
                const age = Date.now() - data.timestamp;

                if (age < data.ttl) {
                    return data.value;
                } else {
                    localStorage.removeItem(cacheKey);
                    return null;
                }
            } catch (e) {
                console.warn('[NetworkOptimizer] 缓存读取失败:', e);
                return null;
            }
        },

        /**
         * 预取关键数据
         */
        prefetchCriticalData: function() {
            // 预取 API 数据（根据实际需求配置）
            const criticalAPIs = [
                // '/api/patient/info',
                // '/api/doctor/info'
            ];

            criticalAPIs.forEach(api => {
                const cachedData = this.getCache(api);
                if (!cachedData) {
                    this.fetchWithCache(api);
                }
            });
        },

        /**
         * 带缓存的请求
         */
        fetchWithCache: async function(url, options = {}) {
            const cacheKey = this.generateCacheKey(url, options);
            const cachedData = this.getCache(cacheKey);

            if (cachedData && !options.skipCache) {
                console.log('[NetworkOptimizer] 缓存命中:', url);
                return Promise.resolve(cachedData);
            }

            try {
                const response = await this.deduplicatedFetch(url, options);
                const data = await response.json();

                // 缓存成功响应
                if (response.ok && data.success) {
                    this.setCache(cacheKey, data, 600000); // 缓存10分钟
                }

                return data;
            } catch (error) {
                console.error('[NetworkOptimizer] 请求失败:', error);
                throw error;
            }
        },

        /**
         * 生成缓存键
         */
        generateCacheKey: function(url, options) {
            const key = url + JSON.stringify(options);
            return this.hashString(key);
        },

        /**
         * 简单的字符串哈希
         */
        hashString: function(str) {
            let hash = 0;
            for (let i = 0; i < str.length; i++) {
                const char = str.charCodeAt(i);
                hash = ((hash << 5) - hash) + char;
                hash = hash & hash; // Convert to 32bit integer
            }
            return hash.toString(36);
        },

        /**
         * 去重请求
         */
        deduplicatedFetch: async function(url, options = {}) {
            const { enableRequestDeduplication } = this.config.networkOptimization;

            if (!enableRequestDeduplication) {
                return fetch(url, options);
            }

            const key = this.generateCacheKey(url, options);

            if (this.pendingRequests.has(key)) {
                console.log('[NetworkOptimizer] 请求去重:', url);
                return this.pendingRequests.get(key);
            }

            const promise = fetch(url, options).finally(() => {
                this.pendingRequests.delete(key);
            });

            this.pendingRequests.set(key, promise);
            return promise;
        },

        /**
         * 初始化网络监控
         */
        initNetworkMonitoring: function() {
            const connection = navigator.connection || navigator.mozConnection || navigator.webkitConnection;

            if (connection) {
                this.handleConnectionChange(connection);
                connection.addEventListener('change', () => this.handleConnectionChange(connection));
            }

            // 监听在线/离线状态
            window.addEventListener('online', () => this.handleOnlineStatusChange(true));
            window.addEventListener('offline', () => this.handleOnlineStatusChange(false));
        },

        /**
         * 处理连接变化
         */
        handleConnectionChange: function(connection) {
            console.log('[NetworkOptimizer] 网络状态变化:', {
                effectiveType: connection.effectiveType,
                downlink: connection.downlink,
                rtt: connection.rtt,
                saveData: connection.saveData
            });

            // 根据网络状况调整策略
            if (connection.effectiveType === '2g' || connection.effectiveType === 'slow-2g') {
                console.log('[NetworkOptimizer] 检测到慢速网络，启用省流模式');
                this.enableDataSaverMode();
            }
        },

        /**
         * 处理在线状态变化
         */
        handleOnlineStatusChange: function(isOnline) {
            console.log('[NetworkOptimizer] 网络状态:', isOnline ? '在线' : '离线');

            if (isOnline) {
                // 重新同步离线时的操作
                this.syncOfflineChanges();
            }
        },

        /**
         * 启用省流模式
         */
        enableDataSaverMode: function() {
            // 禁用非关键动画
            document.documentElement.classList.add('data-saver-mode');

            // 减少图片质量
            document.querySelectorAll('img').forEach(img => {
                if (img.dataset.lowQualitySrc) {
                    img.src = img.dataset.lowQualitySrc;
                }
            });
        },

        /**
         * 同步离线更改
         */
        syncOfflineChanges: function() {
            const offlineChanges = this.getCache('offline_changes');
            if (offlineChanges && offlineChanges.length > 0) {
                console.log('[NetworkOptimizer] 同步离线更改:', offlineChanges.length);
                // 实现离线数据同步逻辑
            }
        },

        /**
         * 初始化资源优化
         */
        initResourceOptimization: function() {
            // 延迟加载非关键 JavaScript
            this.deferNonCriticalScripts();

            // 优化字体加载
            this.optimizeFontLoading();

            // 预热关键路由
            this.preloadCriticalRoutes();
        },

        /**
         * 延迟加载非关键脚本
         */
        deferNonCriticalScripts: function() {
            const nonCriticalSelectors = [
                // 添加非关键脚本的选择器
            ];

            nonCriticalSelectors.forEach(selector => {
                const script = document.querySelector(selector);
                if (script) {
                    script.defer = true;
                    script.async = true;
                }
            });
        },

        /**
         * 优化字体加载
         */
        optimizeFontLoading: function() {
            // 字体显示策略
            document.body.style.fontDisplay = 'swap';

            // 预加载关键字体
            const fonts = [];

            fonts.forEach(fontUrl => {
                const link = document.createElement('link');
                link.rel = 'preload';
                link.as = 'font';
                link.href = fontUrl;
                link.crossOrigin = 'anonymous';
                document.head.appendChild(link);
            });
        },

        /**
         * 预加载关键路由
         */
        preloadCriticalRoutes: function() {
            const criticalRoutes = [
                // 添加关键路由
                // '/patient-profile/profile_mobile.html',
                // '/doctor-management/doctor.html'
            ];

            // 使用 requestIdleCallback 预加载
            if ('requestIdleCallback' in window) {
                requestIdleCallback(() => {
                    criticalRoutes.forEach(route => {
                        const link = document.createElement('link');
                        link.rel = 'prefetch';
                        link.href = route;
                        document.head.appendChild(link);
                    });
                });
            }
        },

        /**
         * 清除所有缓存
         */
        clearAllCache: function() {
            const { localStoragePrefix, sessionStoragePrefix } = this.config.cacheStrategy;

            // 清理 localStorage
            for (let i = localStorage.length - 1; i >= 0; i--) {
                const key = localStorage.key(i);
                if (key.startsWith(localStoragePrefix)) {
                    localStorage.removeItem(key);
                }
            }

            // 清理 sessionStorage
            for (let i = sessionStorage.length - 1; i >= 0; i--) {
                const key = sessionStorage.key(i);
                if (key.startsWith(sessionStoragePrefix)) {
                    sessionStorage.removeItem(key);
                }
            }

            console.log('[NetworkOptimizer] 缓存已清除');
        },

        /**
         * 获取性能指标
         */
        getPerformanceMetrics: function() {
            if (!window.performance || !window.performance.timing) {
                return null;
            }

            const timing = window.performance.timing;
            const navigationStart = timing.navigationStart;

            return {
                // DNS 查询时间
                dnsLookup: timing.domainLookupEnd - timing.domainLookupStart,
                // TCP 连接时间
                tcpConnect: timing.connectEnd - timing.connectStart,
                // 请求响应时间
                requestTime: timing.responseEnd - timing.requestStart,
                // DOM 解析时间
                domParse: timing.domContentLoadedEventEnd - timing.domInteractive,
                // DOM 完成时间
                domComplete: timing.domComplete - navigationStart,
                // 完整页面加载时间
                pageLoadTime: timing.loadEventEnd - navigationStart
            };
        }
    };

    // 自动初始化
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => NetworkOptimizer.init());
    } else {
        NetworkOptimizer.init();
    }

    // 暴露到全局
    window.NetworkOptimizer = NetworkOptimizer;

    // 性能监听
    if ('performance' in window && 'getEntriesByType' in performance) {
        window.addEventListener('load', () => {
            const metrics = NetworkOptimizer.getPerformanceMetrics();
            if (metrics) {
                console.log('[NetworkOptimizer] 性能指标:', metrics);
            }
        });
    }
})();
