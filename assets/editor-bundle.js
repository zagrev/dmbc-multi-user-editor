import { HocuspocusProvider } from '@hocuspocus/provider';

console.debug('[DMBC Editor] plugin initialized');

const collaboratingPosts = new Set();

const unlockCollaboratingPost = () => {
    if (collaboratingPosts.size === 0) {
        return false;
    }

    const editor = window.wp.data.select('core/editor');
    const documentKey = `postType/${editor.getCurrentPostType()}:${editor.getCurrentPostId()}`;
    if (!collaboratingPosts.has(documentKey)) {
        return false;
    }

    window.wp.data.dispatch('core/editor').updatePostLock({ isLocked: false });
    return true;
};

window.wp.hooks.addAction(
    'heartbeat.tick',
    'dmbc-multi-user-editor/post-lock',
    (response) => {
        const lock = response['wp-refresh-post-lock'];
        if (lock && unlockCollaboratingPost()) {
            // Keep heartbeat's lock refresh, but not its single-user takeover error.
            delete lock.lock_error;
        }
    },
    5
);

const getSyncToken = async (objectType, objectId) => {
    const query = new URLSearchParams({ objectType, objectId });
    const response = await window.wp.apiFetch({
        path: `${window.dmbcEditorConfig.authPath}?${query}`,
        method: 'GET',
    });

    if (!response.token || !response.url || !response.room) {
        throw new Error('The collaboration authorization response is incomplete.');
    }

    return response;
};

const createProvider = async (options, providers) => {
    const { objectType, objectId, ydoc, awareness } = options;

    console.debug('[DMBC Editor] provider initialized', { objectType, objectId });

    if (!objectId || typeof objectType !== 'string' || !objectType.startsWith('postType/')) {
        if (providers.length > 0) {
            return providers[0](options);
        }

        throw new Error('No sync provider is available for this document.');
    }

    const authorization = await getSyncToken(objectType, objectId);
    const listeners = new Map();
    console.debug('[DMBC Editor] attempting to connect to editor server', { room: authorization.room });
    const provider = new HocuspocusProvider({
        url: authorization.url,
        name: authorization.room,
        document: ydoc,
        awareness,
        token: async () => {
            if (authorization.token) {
                const token = authorization.token;
                authorization.token = '';
                return token;
            }

            return (await getSyncToken(objectType, objectId)).token;
        },
    });

    const emit = (status, error) => {
        currentEvent = error ? { status, error } : { status };
        for (const listener of listeners.get(status) || []) {
            listener(currentEvent);
        }
    };
    let currentEvent = { status: 'connecting' };

    provider.on('status', ({ status }) => {
        if (status === 'connecting' || status === 'connected' || status === 'disconnected') {
            if (status !== 'disconnected') {
                console.debug('[DMBC Editor] editor server connection status', {
                    room: authorization.room,
                    status,
                });
            }
            emit(status);
        }
    });

    provider.on('outgoingMessage', ({ message }) => {
        console.debug('[DMBC Editor] sending message to editor server', {
            room: authorization.room,
            type: message.constructor.name,
            messageType: message.type,
        });
    });

    provider.on('disconnect', ({ event }) => {
        console.debug('[DMBC Editor] disconnected from editor server', {
            room: authorization.room,
            code: event.code,
            wasClean: event.wasClean,
        });
    });

    provider.on('authenticationFailed', ({ reason }) => {
        emit('disconnected', new Error(reason || 'Collaboration authorization failed.'));
    });

    const documentKey = `${objectType}:${objectId}`;
    collaboratingPosts.add(documentKey);
    unlockCollaboratingPost();

    return {
        destroy: () => {
            collaboratingPosts.delete(documentKey);
            console.debug('[DMBC Editor] destroying provider', { room: authorization.room });
            provider.destroy();
        },
        on: (event, callback) => {
            if (!listeners.has(event)) {
                listeners.set(event, new Set());
            }
            listeners.get(event).add(callback);
            if (event === currentEvent.status) {
                callback(currentEvent);
            }
            return () => listeners.get(event).delete(callback);
        },
    };
};

window.wp.hooks.addFilter(
    'sync.providers',
    'dmbc-multi-user-editor/hocuspocus',
    (providers) => [
        (options) => createProvider(options, providers),
    ]
);
