import test from 'node:test';
import assert from 'node:assert/strict';
import { createAdminPasswordGate, isAdminMutationVisit } from '../../resources/js/lib/adminPasswordGate.js';

function makeGate({ confirmPassword } = {}) {
    const visits = [];
    let prompts = 0;
    let closes = 0;
    const gate = createAdminPasswordGate({
        visit: (url, options) => visits.push({ url, options }),
        confirmPassword: confirmPassword ?? (async () => ({ confirmed_until: 2000 })),
        onPrompt: () => { prompts += 1; },
        onClose: () => { closes += 1; },
        nowSeconds: () => 1000,
    });
    gate.sync({ required: true, confirmed_until: null });
    return { gate, visits, counts: () => ({ prompts, closes }) };
}

test('only admin mutations are gated', () => {
    assert.equal(isAdminMutationVisit({ method: 'post', url: 'https://x.test/admin/payments/1/approve' }), true);
    assert.equal(isAdminMutationVisit({ method: 'delete', url: '/admin/users/1' }), true);
    assert.equal(isAdminMutationVisit({ method: 'get', url: '/admin/payments' }), false);
    assert.equal(isAdminMutationVisit({ method: 'post', url: '/teacher/groups' }), false);
    assert.equal(isAdminMutationVisit({ method: 'post', url: '/confirm-password' }), false);
});

test('holds the operation, then replays it exactly once after confirming', async () => {
    const { gate, visits, counts } = makeGate();
    const operation = {
        url: new URL('https://x.test/admin/payments/1/reject'),
        method: 'post',
        data: { reason: 'غير واضح' },
        preserveScroll: true,
    };

    // First attempt is held before it is ever sent.
    assert.equal(gate.handleBefore(operation), false);
    assert.equal(visits.length, 0);
    assert.equal(counts().prompts, 1);

    await gate.confirm('correct');

    assert.equal(visits.length, 1);
    assert.equal(visits[0].url, 'https://x.test/admin/payments/1/reject');
    assert.equal(visits[0].options.method, 'post');
    assert.deepEqual(visits[0].options.data, { reason: 'غير واضح' });

    // The replay itself is allowed through the gate, and later operations
    // inside the confirmation window are not held again.
    assert.equal(gate.handleBefore(operation), true);
    assert.equal(gate.handleBefore({ ...operation, url: new URL('https://x.test/admin/users') }), true);
    assert.equal(counts().prompts, 1);
});

test('a wrong password executes nothing and keeps the operation held', async () => {
    let attempts = 0;
    const { gate, visits } = makeGate({
        confirmPassword: async () => {
            attempts += 1;
            if (attempts === 1) throw new Error('422');
            return { confirmed_until: 2000 };
        },
    });
    const operation = { url: new URL('https://x.test/admin/subjects'), method: 'post', data: { name: 'رياضيات' } };

    assert.equal(gate.handleBefore(operation), false);
    await assert.rejects(gate.confirm('wrong'));
    assert.equal(visits.length, 0);
    assert.equal(gate.pending, true);

    await gate.confirm('correct');
    assert.equal(visits.length, 1);
});

test('a server 423 prompts and replays the same visit once', async () => {
    const { gate, visits } = makeGate();
    gate.sync({ required: true, confirmed_until: 2000 });
    const operation = { url: new URL('https://x.test/admin/payments/2/approve'), method: 'post', data: {} };

    assert.equal(gate.handleBefore(operation), true);
    assert.equal(gate.handleInvalid({ status: 423 }), true);

    await gate.confirm('correct');
    assert.equal(visits.length, 1);
    assert.equal(visits[0].url, 'https://x.test/admin/payments/2/approve');
});

test('axios admin saves held by a 423 replay once and resolve the caller', async () => {
    const { gate } = makeGate();
    let runs = 0;
    const resultPromise = gate.holdAction(async () => {
        runs += 1;
        return 'saved';
    });

    assert.equal(runs, 0);
    await gate.confirm('correct');
    assert.equal(await resultPromise, 'saved');
    assert.equal(runs, 1);
});

test('cancelling executes nothing', async () => {
    const { gate, visits } = makeGate();
    const operation = { url: new URL('https://x.test/admin/users'), method: 'post', data: {} };

    assert.equal(gate.handleBefore(operation), false);
    gate.cancel();
    assert.equal(gate.pending, false);
    assert.equal(visits.length, 0);
});
