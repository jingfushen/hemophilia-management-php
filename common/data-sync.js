(function (global) {
    'use strict';

    if (global.AppDataSync) return;

    var CHANNEL_NAME = 'hemophilia-data-sync-v1';
    var STORAGE_KEY = 'hemophilia:data-sync:event';
    var EVENT_TYPE = 'hemophilia:data-changed';
    var listeners = [];
    var seen = {};
    var channel = null;
    var targetOrigin = (
        global.location && global.location.origin && global.location.origin !== 'null'
    ) ? global.location.origin : '*';

    function normalizeScopes(scopes) {
        var list = Array.isArray(scopes) ? scopes : [scopes];
        return list
            .map(function (scope) { return String(scope || '').trim(); })
            .filter(function (scope, index, all) {
                return scope && all.indexOf(scope) === index;
            });
    }

    function isValidEvent(event) {
        return !!(
            event &&
            event.type === EVENT_TYPE &&
            typeof event.id === 'string' &&
            Array.isArray(event.scopes)
        );
    }

    function matches(wantedScopes, eventScopes) {
        if (!wantedScopes.length || wantedScopes.indexOf('*') !== -1) return true;
        return wantedScopes.some(function (scope) {
            return eventScopes.indexOf(scope) !== -1;
        });
    }

    function pruneSeen() {
        var ids = Object.keys(seen);
        if (ids.length < 200) return;
        ids
            .sort(function (a, b) { return seen[a] - seen[b]; })
            .slice(0, ids.length - 100)
            .forEach(function (id) { delete seen[id]; });
    }

    function deliver(event) {
        if (!isValidEvent(event) || seen[event.id]) return;
        seen[event.id] = Date.now();
        pruneSeen();

        try {
            global.dispatchEvent(new CustomEvent('app:data-changed', { detail: event }));
        } catch (error) {
            // CustomEvent is an enhancement only; subscriptions below remain authoritative.
        }

        listeners.slice().forEach(function (listener) {
            if (!matches(listener.scopes, event.scopes)) return;
            try {
                listener.handler(event);
            } catch (error) {
                console.error('[AppDataSync] refresh handler failed:', error);
            }
        });
    }

    try {
        if ('BroadcastChannel' in global) {
            channel = new BroadcastChannel(CHANNEL_NAME);
            channel.addEventListener('message', function (message) {
                deliver(message.data);
            });
        }
    } catch (error) {
        channel = null;
    }

    global.addEventListener('storage', function (storageEvent) {
        if (storageEvent.key !== STORAGE_KEY || !storageEvent.newValue) return;
        try {
            deliver(JSON.parse(storageEvent.newValue));
        } catch (error) {
            // Ignore malformed or legacy values.
        }
    });

    global.addEventListener('message', function (messageEvent) {
        if (messageEvent.origin && messageEvent.origin !== global.location.origin) return;
        var message = messageEvent.data;
        if (!message || typeof message !== 'object') return;
        if (message.type === 'dataChanged' && isValidEvent(message.event)) {
            deliver(message.event);
        } else if (isValidEvent(message)) {
            deliver(message);
        }
    });

    global.AppDataSync = {
        publish: function (scopes, detail) {
            var event = {
                type: EVENT_TYPE,
                version: 1,
                id: (global.crypto && typeof global.crypto.randomUUID === 'function')
                    ? global.crypto.randomUUID()
                    : Date.now().toString(36) + '-' + Math.random().toString(36).slice(2),
                timestamp: Date.now(),
                scopes: normalizeScopes(scopes),
                detail: detail && typeof detail === 'object' ? detail : {}
            };

            if (!event.scopes.length) event.scopes = ['all'];
            deliver(event);

            if (channel) {
                try { channel.postMessage(event); } catch (error) {}
            }

            try {
                global.localStorage.setItem(STORAGE_KEY, JSON.stringify(event));
            } catch (error) {
                // Storage may be unavailable in private or restricted browser modes.
            }

            if (global.parent && global.parent !== global) {
                try {
                    global.parent.postMessage(
                        { type: 'dataChanged', event: event },
                        targetOrigin
                    );
                } catch (error) {}
            }

            return event;
        },

        subscribe: function (scopes, handler) {
            if (typeof handler !== 'function') return function () {};
            var listener = {
                scopes: normalizeScopes(scopes || '*'),
                handler: handler
            };
            listeners.push(listener);

            return function () {
                var index = listeners.indexOf(listener);
                if (index !== -1) listeners.splice(index, 1);
            };
        }
    };
})(window);
