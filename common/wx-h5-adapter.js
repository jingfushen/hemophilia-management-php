(function () {
  function getParam(name) {
    try {
      var params = new URLSearchParams(window.location.search || '');
      return params.get(name);
    } catch (e) {
      return null;
    }
  }

  function safeParse(jsonText) {
    try {
      return JSON.parse(jsonText);
    } catch (e) {
      return null;
    }
  }

  function mergeUser(existing, incoming) {
    var base = existing && typeof existing === 'object' ? existing : {};
    var extra = incoming && typeof incoming === 'object' ? incoming : {};
    return Object.assign({}, base, extra);
  }

  function normalizeUser(user) {
    if (!user || typeof user !== 'object') return null;
    var normalized = Object.assign({}, user);
    if (normalized.id != null) normalized.id = parseInt(normalized.id, 10);
    return normalized;
  }

  function syncFromQuery() {
    var patientId = getParam('patient_id');
    var token = getParam('token');
    var source = getParam('source');
    var userInfoRaw = getParam('user_info');

    var existingUser = safeParse(localStorage.getItem('currentUser') || '{}') || {};
    var incomingUser = {};

    if (userInfoRaw) {
      var parsed = safeParse(userInfoRaw);
      if (parsed && typeof parsed === 'object') incomingUser = parsed;
    }

    if (patientId && !incomingUser.id) {
      incomingUser.id = parseInt(patientId, 10);
    }

    var merged = normalizeUser(mergeUser(existingUser, incomingUser));
    if (merged && merged.id) {
      localStorage.setItem('currentUser', JSON.stringify(merged));
    }

    if (token) localStorage.setItem('token', token);
    if (source === 'wxmp') localStorage.setItem('loginType', 'patient');
  }

  // 微信/miniprogram内置浏览器常见问题：返回缓存页不触发完整初始化
  window.addEventListener('pageshow', function (event) {
    if (event && event.persisted) {
      window.location.reload();
    }
  });

  syncFromQuery();
})();
