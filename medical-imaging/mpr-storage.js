(function() {
    const DB_NAME = 'medical_imaging_mpr';
    const DB_VERSION = 1;
    const STORE_NAME = 'series';
    const CURRENT_ID = 'current';

    function openDb() {
        return new Promise((resolve, reject) => {
            if (!window.indexedDB) {
                reject(new Error('当前浏览器不支持 IndexedDB'));
                return;
            }

            const request = indexedDB.open(DB_NAME, DB_VERSION);
            request.onupgradeneeded = function(event) {
                const db = event.target.result;
                if (!db.objectStoreNames.contains(STORE_NAME)) {
                    db.createObjectStore(STORE_NAME, { keyPath: 'id' });
                }
            };
            request.onsuccess = function() {
                resolve(request.result);
            };
            request.onerror = function() {
                reject(request.error || new Error('打开 MPR 共享存储失败'));
            };
        });
    }

    function withStore(mode, callback) {
        return openDb().then(db => new Promise((resolve, reject) => {
            const tx = db.transaction(STORE_NAME, mode);
            const store = tx.objectStore(STORE_NAME);
            let callbackResult;

            tx.oncomplete = function() {
                db.close();
                resolve(callbackResult);
            };
            tx.onerror = function() {
                db.close();
                reject(tx.error || new Error('访问 MPR 共享存储失败'));
            };
            tx.onabort = function() {
                db.close();
                reject(tx.error || new Error('MPR 共享存储事务已取消'));
            };

            callbackResult = callback(store);
        }));
    }

    async function saveCurrent(payload) {
        if (!payload || !payload.seriesInfo || !payload.volume) {
            throw new Error('MPR 共享数据不完整');
        }

        const record = {
            id: CURRENT_ID,
            savedAt: Date.now(),
            seriesInfo: payload.seriesInfo,
            volume: payload.volume,
            volumeRaw: payload.volumeRaw || payload.volume,
            minHU: payload.minHU,
            maxHU: payload.maxHU,
            slope: payload.slope,
            intercept: payload.intercept,
            windowWidth: payload.windowWidth,
            windowCenter: payload.windowCenter,
            spacing: payload.spacing || { x: 1, y: 1, z: 1 }
        };

        await withStore('readwrite', store => store.put(record));
        return record;
    }

    async function loadCurrent() {
        return withStore('readonly', store => new Promise((resolve, reject) => {
            const request = store.get(CURRENT_ID);
            request.onsuccess = function() {
                resolve(request.result || null);
            };
            request.onerror = function() {
                reject(request.error || new Error('读取 MPR 共享数据失败'));
            };
        }));
    }

    window.MPRSharedStorage = {
        saveCurrent,
        loadCurrent
    };
})();
