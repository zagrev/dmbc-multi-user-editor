const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { test } = require('node:test');
const vm = require('node:vm');

const source = readFileSync(join(__dirname, 'editor-bundle.js'), 'utf8')
    .replace("import { HocuspocusProvider } from '@hocuspocus/provider';", '');

const setup = ({ objectId = 42, authorize = true } = {}) => {
    const actions = new Map();
    const filters = new Map();
    const lockUpdates = [];
    const requests = [];
    const providerOptions = [];
    const editor = {
        getCurrentPostType: () => 'post',
        getCurrentPostId: () => objectId,
    };
    const context = {
        console: { debug() {} },
        URLSearchParams,
        HocuspocusProvider: class {
            constructor(options) {
                providerOptions.push(options);
            }
            on() {}
            destroy() {}
        },
        window: {
            dmbcEditorConfig: { authPath: '/dmbc-editor/v1/auth' },
            wp: {
                apiFetch: async (options) => {
                    requests.push(new Request(new URL(options.path, 'http://wordpress.test'), {
                        method: options.method,
                        body: options.data ? JSON.stringify(options.data) : undefined,
                    }));
                    if (!authorize) {
                        throw new Error('Authorization failed.');
                    }
                    return { token: 'test-token', url: 'ws://localhost', room: '42' };
                },
                hooks: {
                    addAction: (name, namespace, callback, priority) => {
                        actions.set(name, { callback, priority });
                    },
                    addFilter: (name, namespace, callback) => filters.set(name, callback),
                },
                data: {
                    select: () => editor,
                    dispatch: () => ({
                        updatePostLock: (lock) => lockUpdates.push(lock),
                    }),
                },
            },
        },
    };
    vm.runInNewContext(source, context);

    return {
        actions,
        lockUpdates,
        requests,
        providerOptions,
        connect: (options = {}) => filters.get('sync.providers')([])[0]({
            objectType: 'postType/post',
            objectId: 42,
            ydoc: {},
            awareness: {},
            ...options,
        }),
        tick: (response) => actions.get('heartbeat.tick').callback(response),
    };
};

test('authorization sends encoded document parameters in a bodyless GET', async () => {
    const app = setup();
    await app.connect({ objectType: 'postType/custom_post-type', objectId: 123 });
    const request = app.requests[0];
    const url = new URL(request.url);
    assert.equal(request.method, 'GET');
    assert.equal(request.body, null);
    assert.equal(url.pathname, '/dmbc-editor/v1/auth');
    assert.equal(url.searchParams.get('objectType'), 'postType/custom_post-type');
    assert.equal(url.searchParams.get('objectId'), '123');
});

test('token renewal uses the same bodyless authorization request', async () => {
    const app = setup();
    await app.connect();
    const getToken = app.providerOptions[0].token;
    assert.equal(await getToken(), 'test-token');
    assert.equal(app.requests.length, 1);
    assert.equal(await getToken(), 'test-token');
    assert.equal(app.requests.length, 2);
    assert.equal(app.requests[1].url, app.requests[0].url);
    assert.equal(app.requests[1].body, null);
});

test('an active provider clears the initial single-user lock', async () => {
    const app = setup();
    await app.connect();
    assert.equal(app.lockUpdates.length, 1);
    assert.equal(app.lockUpdates[0].isLocked, false);
});

test('collaborative heartbeat removes takeover errors before core handles them', async () => {
    const app = setup();
    await app.connect();
    const response = {
        'wp-refresh-post-lock': { lock_error: { name: 'Another editor' }, new_lock: '123:7' },
        unrelated: { value: true },
    };
    app.tick(response);
    assert.ok(app.actions.get('heartbeat.tick').priority < 10);
    assert.deepEqual(response, {
        'wp-refresh-post-lock': { new_lock: '123:7' },
        unrelated: { value: true },
    });
});

test('provider destruction restores normal heartbeat locking', async () => {
    const app = setup();
    const provider = await app.connect();
    provider.destroy();
    const lock = { lock_error: { name: 'Another editor' } };
    app.tick({ 'wp-refresh-post-lock': lock });
    assert.ok(lock.lock_error);
    assert.equal(app.lockUpdates.length, 1);
});

test('a provider for another post does not bypass the current post lock', async () => {
    const app = setup({ objectId: 99 });
    await app.connect();
    const lock = { lock_error: { name: 'Another editor' } };
    app.tick({ 'wp-refresh-post-lock': lock });
    assert.ok(lock.lock_error);
    assert.equal(app.lockUpdates.length, 0);
});

test('a provider for another post type does not bypass the current post lock', async () => {
    const app = setup();
    await app.connect({ objectType: 'postType/page' });
    const lock = { lock_error: { name: 'Another editor' } };
    app.tick({ 'wp-refresh-post-lock': lock });
    assert.ok(lock.lock_error);
    assert.equal(app.lockUpdates.length, 0);
});

test('failed authorization preserves normal locking and reports the error', async () => {
    const app = setup({ authorize: false });
    await assert.rejects(app.connect(), /Authorization failed/);
    const lock = { lock_error: { name: 'Another editor' } };
    app.tick({ 'wp-refresh-post-lock': lock });
    assert.ok(lock.lock_error);
    assert.equal(app.lockUpdates.length, 0);
});
