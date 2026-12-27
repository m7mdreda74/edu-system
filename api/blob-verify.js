import crypto from 'node:crypto';
import { get, head } from '@vercel/blob';

// Server-to-server verification for OIDC-only Blob stores. PHP
// (CurriculumBlobUpload) signs {pathname, blob_url, hash, expires_at_ms}
// with APP_KEY; this function heads the private object with Vercel OIDC
// credentials and, when asked (payment receipts), hashes the real bytes.
const MAX_HASH_BYTES = 8 * 1024 * 1024;
const ALLOWED_PREFIXES = [
    'curriculum/',
    'payments/receipts/',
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
        throw new Error('Missing verify token.');
    }

    const expectedSignature = crypto
        .createHmac('sha256', signingKey)
        .update(encodedPayload)
        .digest('hex');
    const supplied = Buffer.from(suppliedSignature, 'hex');
    const expected = Buffer.from(expectedSignature, 'hex');

    if (supplied.length !== expected.length || !crypto.timingSafeEqual(supplied, expected)) {
        throw new Error('Invalid verify token.');
    }

    const payload = JSON.parse(Buffer.from(encodedPayload, 'base64url').toString('utf8'));
    const pathname = String(payload?.pathname ?? '');
    const blobUrl = payload?.blob_url ? String(payload.blob_url) : null;
    const expiresAt = Number(payload?.expires_at_ms ?? 0);

    if (
        !ALLOWED_PREFIXES.some((prefix) => pathname.startsWith(prefix))
        || pathname.includes('//')
        || pathname.includes('..')
        || pathname.includes('\\')
        || !Number.isInteger(expiresAt)
        || expiresAt <= Date.now()
        || expiresAt > Date.now() + 5 * 60 * 1000 + 5000
    ) {
        throw new Error('Expired or invalid verify token.');
    }

    if (blobUrl) {
        const parsedUrl = new URL(blobUrl);
        const blobPathname = decodeURIComponent(parsedUrl.pathname.replace(/^\//, ''));

        if (
            parsedUrl.protocol !== 'https:'
            || !parsedUrl.hostname.endsWith('.blob.vercel-storage.com')
            || parsedUrl.username
            || parsedUrl.password
            || parsedUrl.port
            || blobPathname !== pathname
        ) {
            throw new Error('Invalid Blob URL in verify token.');
        }
    }

    return { pathname, blobUrl, withHash: payload?.hash === true };
}

function parseBody(body) {
    if (typeof body === 'string') {
        return JSON.parse(body);
    }
    if (Buffer.isBuffer(body)) {
        return JSON.parse(body.toString('utf8'));
    }
    return body;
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
        const { pathname, blobUrl, withHash } = verifyToken(parseBody(request.body)?.token);
        const auth = blobAuthOptions();
        const meta = await head(blobUrl || pathname, auth);

        const result = {
            size: meta.size,
            content_type: meta.contentType || '',
        };

        if (withHash) {
            if (meta.size > MAX_HASH_BYTES) {
                throw new Error('Object too large to hash.');
            }
            const download = await get(blobUrl || pathname, {
                ...auth,
                access: 'private',
                useCache: false,
            });
            if (!download || download.statusCode !== 200) {
                throw new Error('Object not found.');
            }
            const hash = crypto.createHash('sha256');
            let total = 0;
            for await (const chunk of download.stream) {
                total += chunk.length;
                if (total > MAX_HASH_BYTES) {
                    throw new Error('Object too large to hash.');
                }
                hash.update(chunk);
            }
            result.size = total;
            result.sha256 = hash.digest('hex');
        }

        return response.status(200).json(result);
    } catch (error) {
        console.error(
            'Private Blob verify failed.',
            error instanceof Error ? error.message : 'Unknown error',
        );

        return response.status(400).json({ error: 'تعذر التحقق من الملف المرفوع.' });
    }
}
