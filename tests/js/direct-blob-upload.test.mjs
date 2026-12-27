import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    uploadDirectToBlob,
    contentTypeForFile,
    directUploadErrorMessage,
} from '../../resources/js/lib/directBlobUpload.js';

test('direct upload follows authorize -> presigned handle -> PUT contract', async () => {
    const calls = [];
    const http = {
        async post(url, payload) {
            calls.push({ url, payload });
            if (url === '/authorize') {
                return { data: { authorization: 'signed-token', pathname: 'worksheets/7/file.pdf' } };
            }
            return { data: { upload_url: 'https://blob.example/presigned' } };
        },
    };
    const fetchImpl = async (url, options) => {
        calls.push({ url, method: options.method, body: options.body });
        return {
            ok: true,
            async json() {
                return { url: 'https://store.private.blob.vercel-storage.com/worksheets/7/file.pdf', pathname: 'worksheets/7/file.pdf' };
            },
        };
    };

    const file = { name: 'file.pdf', size: 123 };
    const blob = await uploadDirectToBlob({
        authorizeUrl: '/authorize',
        handleUrl: '/api/blob-upload',
        authorizePayload: { extension: 'pdf', content_type: 'application/pdf', file_size: 123 },
        file,
        http,
        fetchImpl,
    });

    assert.equal(blob.pathname, 'worksheets/7/file.pdf');
    assert.deepEqual(calls[0], {
        url: '/authorize',
        payload: { extension: 'pdf', content_type: 'application/pdf', file_size: 123 },
    });
    // The handle endpoint expects the flat {pathname, authorization} shape,
    // not the @vercel/blob/client SDK protocol.
    assert.deepEqual(calls[1], {
        url: '/api/blob-upload',
        payload: { pathname: 'worksheets/7/file.pdf', authorization: 'signed-token' },
    });
    assert.equal(calls[2].method, 'PUT');
    assert.equal(calls[2].body, file);
});

test('curriculum flow keeps its client-built pathname when authorize echoes it', async () => {
    const http = {
        async post(url, payload) {
            if (url === '/authorize') {
                return { data: { authorization: 'tok', pathname: payload.pathname } };
            }
            assert.equal(payload.pathname, 'curriculum/1/exam/2/paper.pdf');
            return { data: { upload_url: 'https://blob.example/put' } };
        },
    };
    const blob = await uploadDirectToBlob({
        authorizeUrl: '/authorize',
        authorizePayload: { kind: 'exam', target_id: 2, pathname: 'curriculum/1/exam/2/paper.pdf', file_size: 1 },
        file: { name: 'paper.pdf', size: 1 },
        http,
        fetchImpl: async () => ({
            ok: true,
            async json() {
                return { url: 'https://store.private.blob.vercel-storage.com/curriculum/1/exam/2/paper.pdf', pathname: 'curriculum/1/exam/2/paper.pdf' };
            },
        }),
    });
    assert.match(blob.url, /paper\.pdf$/);
});

test('failed PUT and invalid authorize responses reject', async () => {
    await assert.rejects(
        uploadDirectToBlob({
            authorizeUrl: '/authorize',
            file: { name: 'a.pdf' },
            http: { async post() { return { data: {} }; } },
            fetchImpl: async () => ({ ok: true, async json() { return {}; } }),
        }),
        /authorization/,
    );

    await assert.rejects(
        uploadDirectToBlob({
            authorizeUrl: '/authorize',
            file: { name: 'a.pdf' },
            http: {
                async post(url) {
                    return url === '/authorize'
                        ? { data: { authorization: 'tok', pathname: 'worksheets/1/a.pdf' } }
                        : { data: { upload_url: 'https://blob.example/put' } };
                },
            },
            fetchImpl: async () => ({ ok: false, async json() { return {}; } }),
        }),
        /Blob upload failed/,
    );
});

test('content type resolution and Arabic error extraction', () => {
    const map = { pdf: 'application/pdf', jpg: 'image/jpeg' };
    assert.equal(contentTypeForFile({ name: 'scan.PDF', type: '' }, map), 'application/pdf');
    assert.equal(contentTypeForFile({ name: 'scan.gif', type: 'image/gif' }, map), 'image/gif');

    assert.equal(
        directUploadErrorMessage({ response: { data: { errors: { file: ['حجم الملف كبير.'] } } } }),
        'حجم الملف كبير.',
    );
    assert.equal(
        directUploadErrorMessage({ response: { data: { error: 'تعذر تجهيز رفع الملف. حاول مرة أخرى.' } } }),
        'تعذر تجهيز رفع الملف. حاول مرة أخرى.',
    );
    assert.equal(directUploadErrorMessage(new Error('boom')), 'تعذر رفع الملف. حاول مرة أخرى.');
});

test('GroupWorkspace no longer uses the blob client SDK protocol', () => {
    const page = readFileSync(
        new URL('../../resources/js/Pages/Teacher/GroupWorkspace.vue', import.meta.url),
        'utf8',
    );
    assert.doesNotMatch(page, /@vercel\/blob\/client|clientPayload|auth\.token/);
    assert.match(page, /uploadDirectToBlob/);
});
