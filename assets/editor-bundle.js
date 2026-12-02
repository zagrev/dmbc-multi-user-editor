import { HocuspocusProvider } from '@hocuspocus/provider';

const getSyncToken = async (objectType, objectId) => {
    const response = await window.wp.apiFetch({
        path: window.dmbcEditorConfig.authPath,
        method: 'GET',
        data: { objectType, objectId },
    });

    if (!response.token || !response.url || !response.room) {
        throw new Error('The collaboration authorization response is incomplete.');
    }

    return response;
};

const createProvider = async (options, providers) => {
    const { objectType, objectId, ydoc, awareness } = options;

    if (!objectId || typeof objectType !== 'string' || !objectType.startsWith('postType/')) {
        if (providers.length > 0) {
            return providers[0](options);
        }

        throw new Error('No sync provider is available for this document.');
    }

    const authorization = await getSyncToken(objectType, objectId);
    const listeners = new Map();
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
            emit(status);
        }
    });

    provider.on('authenticationFailed', ({ reason }) => {
        emit('disconnected', new Error(reason || 'Collaboration authorization failed.'));
    });

    return {
        destroy: () => provider.destroy(),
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
