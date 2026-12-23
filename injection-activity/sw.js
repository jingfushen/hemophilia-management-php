const CACHE_NAME = 'hemophilia-activity-monitor-v2';
const urlsToCache = [
  '/injection-activity/activity_mobile.html',
  '/injection-activity/css/activity_mobile.css',
  '/injection-activity/manifest.json',
  '/common/auth.js'
];

// 开发环境：禁用缓存（生产环境可注释掉）
const IS_DEVELOPMENT = true;

self.addEventListener('install', event => {
  // 开发环境：不缓存任何内容
  if (IS_DEVELOPMENT) {
    self.skipWaiting();
    return;
  }
  
  event.waitUntil(
    caches.open(CACHE_NAME)
      .then(cache => cache.addAll(urlsToCache))
  );
  self.skipWaiting();
});

self.addEventListener('activate', event => {
  event.waitUntil(
    caches.keys().then(cacheNames => {
      return Promise.all(
        cacheNames.filter(name => name !== CACHE_NAME)
          .map(name => caches.delete(name))
      );
    })
  );
  self.clients.claim();
});

self.addEventListener('fetch', event => {
  // 开发环境：直接从网络获取，不缓存
  if (IS_DEVELOPMENT) {
    event.respondWith(fetch(event.request));
    return;
  }
  
  event.respondWith(
    caches.match(event.request)
      .then(response => {
        if (response) {
          return response;
        }
        return fetch(event.request);
      })
  );
});
