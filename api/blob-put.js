import crypto from 'node:crypto';
import { put } from '@vercel/blob';

// Server-to-server private upload for OIDC-only Blob stores. PHP
// (PrivateBlobStorage) signs {pathname, content_type, expires_at_ms} with
// APP_KEY and posts the raw bytes; this function holds the Vercel OIDC
// credentials PHP cannot use. Request bodies stay under the serverless cap.
const MAX_PUT_BYTES = 4 * 1024 * 1024;
const ALLOWED_PREFIXES = [
    'payout-receipts/',
    'chat_attachments/',
    'submissions/',
    'quiz_essays/',
    'materials/',
    'worksheets/',
    'resources/',
    'images/',
];

function blobAuthOptions() {
    const oidcToken = process.env.VERCEL_OIDC_TOKEN;
    const storeId = process.env.BLOB_STORE_ID;

    if (oidcToken && storeId) {
        return { oidcToken, storeId };
    }

    const token = process.env.BLOB_READ_WRITE_TOKEN;

    return {
        ...(token ? { token } : {}),
        ...(storeId ? { storeId } : {}),
    };
}

function verifyToken(token) {
    const signingKey = process.env.APP_KEY;
    const [encodedPayload, suppliedSignature, extra] = String(token ?? '').split('.');

    if (!signingKey || !encodedPayload || !suppliedSignature || extra !== undefined) {
        throw new Error('Missing upload token.');
    }

    const expectedSignature = crypto
        .createHmac('sha256', signingKey)
        .update(encodedPayload)
        .digest('hex');
    const supplied = Buffer.from(suppliedSignature, 'hex');
    const expected = Buffer.from(expectedSignature, 'hex');

    if (supplied.length !== expected.length || !crypto.timingSafeEqual(supplied, expected)) {
        throw new Error('Invalid upload token.');
    }

    const payload = JSON.parse(Buffer.from(encodedPayload, 'base64url').toString('utf8'));
    const pathname = String(payload?.pathname ?? '');
    const contentType = String(payload?.content_type ?? '');
    const expiresAt = Number(payload?.expires_at_ms ?? 0);

    if (
        !ALLOWED_PREFIXES.some((prefix) => pathname.startsWith(prefix))
        || pathname.length > 950
        || pathname.includes('//')
        || pathname.includes('..')
        || pathname.includes('\\')
        || !contentType
        || !Number.isInteger(expiresAt)
        || expiresAt <= Date.now()
        || expiresAt > Date.now() + 5 * 60 * 1000 + 5000
    ) {
        throw new Error('Expired or invalid upload token.');
    }

    return { pathname, contentType };
}

async function readBody(request) {
    if (Buffer.isBuffer(request.body)) {
        return request.body;
    }
    if (typeof request.body === 'string') {
        return Buffer.from(request.body);
    }
    if (request.body && typeof request.body === 'object' && !Buffer.isBuffer(request.body)) {
        // Runtime already parsed a JSON-ish body; re-serialize the bytes.
        return Buffer.from(JSON.stringify(request.body));
    }
    const chunks = [];
    let total = 0;
    for await (const chunk of request) {
        total += chunk.length;
        if (total > MAX_PUT_BYTES) {
            throw new Error('Upload too large.');
        }
        chunks.push(chunk);
    }
    return Buffer.concat(chunks);
}

export default async function handler(request, response) {
    response.setHeader('X-Content-Type-Options', 'nosniff');
    response.setHeader('X-Frame-Options', 'DENY');
    response.setHeader('Referrer-Policy', 'no-referrer');
    response.setHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");

    if (request.method !== 'POST') {
        response.setHeader('Allow', 'POST');
        return response.status(405).json({ error: 'طريقة الطلب غير مسموحة.' });
    }

    try {
        const { pathname, contentType } = verifyToken(request.headers['x-blob-put-token']);
        const body = await readBody(request);

        if (body.length < 1 || body.length > MAX_PUT_BYTES) {
            throw new Error('Upload too large.');
        }

        const blob = await put(pathname, body, {
            ...blobAuthOptions(),
            access: 'private',
            contentType,
            addRandomSuffix: false,
        });

        return response.status(200).json({ url: blob.url, pathname: blob.pathname });
    } catch (error) {
        console.error(
            'Private Blob put failed.',
            error instanceof Error ? error.message : 'Unknown error',
        );

        return response.status(400).json({ error: 'تعذر رفع الملف إلى التخزين الدائم.' });
    }
}
