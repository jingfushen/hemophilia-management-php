/**
 * 全局 API 认证拦截器
 * 自动为所有 fetch 请求注入 Bearer token
 * 只需在 HTML 中 <script src="../common/auth-interceptor.js"></script> 即可
 */
(function() {
    'use strict';

    const AUTH_KEYS = ['currentUser', 'loginType', 'loginTime', 'sessionExpire', 'authToken'];

    // 从 localStorage 获取 token
    function getToken() {
        return localStorage.getItem('authToken') || '';
    }

    function clearSession() {
        AUTH_KEYS.forEach(function(key) {
            localStorage.removeItem(key);
        });
    }

    function hasUsableSession() {
        const token = getToken();
        const expireStr = localStorage.getItem('sessionExpire');
        const userStr = localStorage.getItem('currentUser');

        if (!token || !userStr) {
            return false;
        }

        if (expireStr && Date.now() > parseInt(expireStr, 10)) {
            clearSession();
            return false;
        }

        try {
            const user = JSON.parse(userStr);
            return !!(user && (user.id || user.patient_id || user.patientId));
        } catch (e) {
            clearSession();
            return false;
        }
    }

    function loginUrl() {
        return '../patient-messages/patient_login.html?redirect=' + encodeURIComponent(window.location.href);
    }

    // 需要跳过的路径（公共端点）
    const PUBLIC_PATTERNS = [
        '/patient_login.php',
        '/patient_register.php',
        '/doctor_login.php',
        '/admin.php?action=login',
    ];

    function isPublic(url) {
        try {
            const urlObj = new URL(url, window.location.origin);
            const path = urlObj.pathname;
            const full = path + (urlObj.search || '');
            return PUBLIC_PATTERNS.some(p => full.includes(p));
        } catch (e) {
            return false;
        }
    }

    // 保存原始 fetch
    const originalFetch = window.fetch;

    // 重写 fetch
    window.fetch = function(input, init = {}) {
        const url = typeof input === 'string' ? input : (input.url || '');
        init = init || {};

        // 只注入 API 请求（同域），跳过公共端点
        if (!isPublic(url)) {
            const token = getToken();
            if (token) {
                init.headers = init.headers || {};
                if (Array.isArray(init.headers)) {
                    init.headers = init.headers.slice();
                    init.headers.push(['Authorization', 'Bearer ' + token]);
                } else if (init.headers instanceof Headers) {
                    init.headers.set('Authorization', 'Bearer ' + token);
                } else {
                    init.headers = Object.assign({}, init.headers);
                    init.headers['Authorization'] = 'Bearer ' + token;
                }
            }
        }

        return originalFetch.call(this, input, init).then(function(response) {
            if (response.status === 401 && !isPublic(url)) {
                clearSession();
            }
            return response;
        });
    };

    window.PatientAuth = Object.assign(window.PatientAuth || {}, {
        getToken: getToken,
        clearSession: clearSession,
        hasUsableSession: hasUsableSession,
        loginUrl: loginUrl,
        requireSession: function() {
            if (hasUsableSession()) return true;
            clearSession();
            window.location.href = loginUrl();
            return false;
        }
    });

    console.log('[Auth] 全局认证拦截器已启动');
})();
