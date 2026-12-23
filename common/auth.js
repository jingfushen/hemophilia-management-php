/**
 * 登录状态管理工具（安全增强版）
 * 支持：会话过期、API认证头、自动刷新、统一登出
 */

const AuthManager = {
    // 存储键名
    STORAGE_KEYS: {
        CURRENT_USER: 'currentUser',
        LOGIN_TYPE: 'loginType',
        LOGIN_TIME: 'loginTime',
        SESSION_EXPIRE: 'sessionExpire',  // 过期时间戳
        AUTH_TOKEN: 'authToken'           // 服务端颁发的会话 token
    },

    // 配置
    SESSION_EXPIRE_MS: 30 * 24 * 60 * 60 * 1000,  // 30天过期（患者模块）
    WARNING_BEFORE_EXPIRE: 30 * 60 * 1000,   // 提前30分钟提醒

    /**
     * 存储登录用户信息（带时间戳和会话 token）
     * @param {Object} userInfo - 用户信息对象
     * @param {string} loginType - 'patient' 或 'doctor'
     * @param {string} authToken - 服务端颁发的会话 token（可选，默认从响应中读取）
     */
    setCurrentUser(userInfo, loginType, authToken) {
        const now = Date.now();
        localStorage.setItem(this.STORAGE_KEYS.CURRENT_USER, JSON.stringify(userInfo));
        localStorage.setItem(this.STORAGE_KEYS.LOGIN_TYPE, loginType || 'patient');
        localStorage.setItem(this.STORAGE_KEYS.LOGIN_TIME, now.toString());
        localStorage.setItem(this.STORAGE_KEYS.SESSION_EXPIRE, (now + this.SESSION_EXPIRE_MS).toString());
        if (authToken) {
            localStorage.setItem(this.STORAGE_KEYS.AUTH_TOKEN, authToken);
        }
    },

    /**
     * 获取当前登录用户信息
     * @returns {Object|null} 用户信息对象或null（过期返回null）
     */
    getCurrentUser() {
        if (!this.isLoggedIn()) return null;
        const userStr = localStorage.getItem(this.STORAGE_KEYS.CURRENT_USER);
        try {
            return JSON.parse(userStr);
        } catch (e) {
            this.logout();
            return null;
        }
    },

    /**
     * 获取登录类型
     */
    getLoginType() {
        return localStorage.getItem(this.STORAGE_KEYS.LOGIN_TYPE) || 'patient';
    },

    /**
     * 检查是否已登录（含过期检查）
     * @returns {boolean}
     */
    isLoggedIn() {
        const userStr = localStorage.getItem(this.STORAGE_KEYS.CURRENT_USER);
        if (!userStr) return false;

        // 检查会话过期
        const expireStr = localStorage.getItem(this.STORAGE_KEYS.SESSION_EXPIRE);
        if (expireStr) {
            if (Date.now() > parseInt(expireStr)) {
                this.logout();
                return false;
            }
        }

        // 验证用户数据完整性
        try {
            const user = JSON.parse(userStr);
            if (!user || !user.id || !user.phone) {
                this.logout();
                return false;
            }
        } catch (e) {
            this.logout();
            return false;
        }

        return true;
    },

    /**
     * 获取剩余会话时间（毫秒）
     */
    getRemainingTime() {
        const expireStr = localStorage.getItem(this.STORAGE_KEYS.SESSION_EXPIRE);
        if (!expireStr) return 0;
        return Math.max(0, parseInt(expireStr) - Date.now());
    },

    /**
     * 获取剩余时间的人类可读格式
     */
    getRemainingTimeText() {
        const ms = this.getRemainingTime();
        if (ms <= 0) return '已过期';
        const minutes = Math.floor(ms / 60000);
        if (minutes >= 60) {
            const hours = Math.floor(minutes / 60);
            const mins = minutes % 60;
            return hours + '小时' + mins + '分钟';
        }
        return minutes + '分钟';
    },

    /**
     * 刷新会话（续期）
     */
    refreshSession() {
        const expireStr = localStorage.getItem(this.STORAGE_KEYS.SESSION_EXPIRE);
        if (!expireStr) return;
        const now = Date.now();
        localStorage.setItem(this.STORAGE_KEYS.LOGIN_TIME, now.toString());
        localStorage.setItem(this.STORAGE_KEYS.SESSION_EXPIRE, (now + this.SESSION_EXPIRE_MS).toString());
    },

    /**
     * 退出登录（清除所有认证数据）
     */
    logout() {
        localStorage.removeItem(this.STORAGE_KEYS.CURRENT_USER);
        localStorage.removeItem(this.STORAGE_KEYS.LOGIN_TYPE);
        localStorage.removeItem(this.STORAGE_KEYS.LOGIN_TIME);
        localStorage.removeItem(this.STORAGE_KEYS.SESSION_EXPIRE);
        localStorage.removeItem(this.STORAGE_KEYS.AUTH_TOKEN);
    },

    /**
     * 重定向到登录页面
     */
    redirectToLogin(reason) {
        const currentUrl = encodeURIComponent(window.location.href);
        let loginPage;
        const loginType = this.getLoginType();
        // 根据当前登录类型跳转到对应登录页
        if (loginType === 'doctor') {
            loginPage = '../doctor-messages/doctor_login.html';
        } else {
            loginPage = '../patient-messages/patient_login.html';
        }
        if (reason) {
            alert(reason);
        }
        window.location.href = loginPage + '?redirect=' + currentUrl;
    },

    /**
     * 检查登录状态，未登录或过期则跳转
     * @returns {boolean}
     */
    requireAuth() {
        if (!this.isLoggedIn()) {
            this.redirectToLogin('登录已过期，请重新登录');
            return false;
        }
        return true;
    },

    /**
     * 为 fetch 请求附加认证头
     * @param {Object} headers - 可选的已有 headers
     * @returns {Object} 增强后的 headers
     */
    getAuthHeaders(headers) {
        const h = headers || {};
        const token = localStorage.getItem(this.STORAGE_KEYS.AUTH_TOKEN);
        if (token) {
            h['Authorization'] = 'Bearer ' + token;
        }
        return h;
    },

    /**
     * 安全的 fetch 封装（自动带认证头 + 处理401）
     * @param {string} url
     * @param {Object} options - fetch 选项
     * @returns {Promise<Response>}
     */
    async authFetch(url, options) {
        if (!this.isLoggedIn()) {
            this.redirectToLogin('登录已过期，请重新登录');
            return Promise.reject(new Error('未登录'));
        }

        const opts = Object.assign({}, options, {
            headers: this.getAuthHeaders(options ? options.headers : {})
        });

        const response = await fetch(url, opts);

        // 处理 401 - 会话过期
        if (response.status === 401) {
            this.logout();
            this.redirectToLogin('登录已过期，请重新登录');
            return Promise.reject(new Error('会话过期'));
        }

        return response;
    },

    /**
     * 启动会话过期监听
     * @param {Function} onWarning - 即将过期回调
     * @param {Function} onExpired - 已过期回调
     */
    startSessionMonitor(onWarning, onExpired) {
        const checkInterval = 60 * 1000; // 每分钟检查一次

        setInterval(() => {
            const remaining = this.getRemainingTime();

            if (remaining <= 0) {
                if (typeof onExpired === 'function') onExpired();
                else this.redirectToLogin('登录已过期，请重新登录');
            } else if (remaining <= this.WARNING_BEFORE_EXPIRE) {
                if (typeof onWarning === 'function') {
                    onWarning(this.getRemainingTimeText());
                }
            }
        }, checkInterval);

        // 用户有任何操作时自动续期（可选，防止操作中断）
        const renewEvents = ['click', 'keydown', 'scroll', 'touchstart'];
        let renewTimer = null;
        const renewDebounce = () => {
            clearTimeout(renewTimer);
            renewTimer = setTimeout(() => {
                if (this.isLoggedIn()) {
                    this.refreshSession();
                }
            }, 5000);
        };
        renewEvents.forEach(event => {
            document.addEventListener(event, renewDebounce, { passive: true });
        });
    },

    /**
     * 对删除等敏感操作进行二次确认
     * @param {string} message - 确认消息
     * @returns {boolean}
     */
    confirmSensitiveAction(message) {
        return confirm(message || '确定要执行此操作吗？此操作可能不可撤销。');
    }
};

// 导出
if (typeof module !== 'undefined' && module.exports) {
    module.exports = AuthManager;
}
