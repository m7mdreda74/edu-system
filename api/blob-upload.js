import crypto from 'node:crypto';
import { issueSignedToken, presignUrl } from '@vercel/blob';

const ALLOWED_KINDS = new Set(['booklet', 'homework', 'exam', 'video', 'resource', 'receipt', 'teacher-assessment', 'student-submission']);
const MAX_UPLOAD_BYTES = 25 * 1024 * 1024;
const MAX_VIDEO_UPLOAD_BYTES = 512 * 1024 * 1024;
const MAX_RECEIPT_UPLOAD_BYTES = 8 * 1024 * 1024;
const MAX_ASSESSMENT_UPLOAD_BYTES = 10 * 1024 * 1024;
const ALLOWED_CONTENT_TYPES = new Set([
    'application/msword',
    'application/pdf',
    'application/vnd.oasis.opendocument.text',
    'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'application/zip',
    'application/vnd.ms-powerpoint',
    'image/jpeg',
    'image/png',
    'image/webp',
    'video/mp4',
    'video/quicktime',
    'video/webm',
    'video/x-m4v',
]);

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

function parseBody(body) {
    if (typeof body === 'string') {
        return JSON.parse(body);
    }

    if (Buffer.isBuffer(body)) {
        return JSON.parse(body.toString('utf8'));
    }

    return body;
}

function verifyAuthorization(token, pathname) {
    const signingKey = process.env.APP_KEY;
    const [encodedPayload, suppliedSignature, extra] = String(token ?? '').split('.');

    if (!signingKey || !encodedPayload || !suppliedSignature || extra !== undefined) {
        throw new Error('Missing upload authorization.');
    }

    const expectedSignature = crypto
        .createHmac('sha256', signingKey)
        .update(encodedPayload)
        .digest('hex');

    const supplied = Buffer.from(suppliedSignature, 'hex');
    const expected = Buffer.from(expectedSignature, 'hex');

    if (
        supplied.length !== expected.length
        || !crypto.timingSafeEqual(supplied, expected)
    ) {
        throw new Error('Invalid upload authorization.');
    }

    const payload = JSON.parse(
        Buffer.from(encodedPayload, 'base64url').toString('utf8'),
    );

    const isReceipt = payload.kind === 'receipt';
    const isAssessment = payload.kind === 'teacher-assessment' || payload.kind === 'student-submission';
    if (
        payload.pathname !== pathname
        || !ALLOWED_KINDS.has(payload.kind)
        || (isReceipt
            ? (!Number.isInteger(payload.student_id) || !Number.isInteger(payload.subscription_id))
            : isAssessment
                ? (!Number.isInteger(payload.user_id)
                    || (payload.kind === 'student-submission' && !Number.isInteger(payload.target_id)))
                : (!Number.isInteger(payload.teacher_id) || !Number.isInteger(payload.target_id)))
        || !Number.isInteger(payload.max_bytes)
        || payload.max_bytes < 1
        || payload.max_bytes > MAX_VIDEO_UPLOAD_BYTES
        || !Array.isArray(payload.allowed_content_types)
        || payload.allowed_content_types.some((contentType) => !ALLOWED_CONTENT_TYPES.has(contentType))
        || !Number.isInteger(payload.expires_at_ms)
        || payload.expires_at_ms <= Date.now()
    ) {
        throw new Error('Expired or mismatched upload authorization.');
    }

    const prefix = isReceipt
        ? `payments/receipts/${payload.student_id}/${payload.subscription_id}/`
        : payload.kind === 'teacher-assessment'
            ? `worksheets/${payload.user_id}/`
            : payload.kind === 'student-submission'
                ? `submissions/${payload.user_id}/${payload.target_id}/`
                : `curriculum/${payload.teacher_id}/${payload.kind}/${payload.target_id}/`;

    const extension = pathname.split('.').pop()?.toLowerCase() ?? '';
    const isVideo = new Set(['m4v', 'mov', 'mp4', 'webm']).has(extension);
    const isReceiptExtension = new Set(['jpg', 'jpeg', 'png', 'webp', 'pdf']).has(extension);
    const isTeacherAssessmentExtension = new Set(['pdf', 'doc', 'docx', 'odt', 'ppt', 'pptx', 'zip', 'png', 'jpg', 'jpeg']).has(extension);
    const isStudentSubmissionExtension = new Set(['pdf', 'docx', 'png', 'jpg', 'jpeg']).has(extension);

    if (
        !pathname.startsWith(prefix)
        || pathname.length > 950
        || pathname.includes('//')
        || (isReceipt
            ? (!isReceiptExtension || payload.max_bytes > MAX_RECEIPT_UPLOAD_BYTES || isVideo)
            : payload.kind === 'teacher-assessment'
                ? (!isTeacherAssessmentExtension || payload.max_bytes > MAX_ASSESSMENT_UPLOAD_BYTES || isVideo)
                : payload.kind === 'student-submission'
                    ? (!isStudentSubmissionExtension || payload.max_bytes > MAX_ASSESSMENT_UPLOAD_BYTES || isVideo)
                    : ((payload.kind === 'video') !== isVideo || payload.max_bytes > MAX_UPLOAD_BYTES && payload.kind !== 'video'))
    ) {
        throw new Error('Invalid upload pathname.');
    }

    return payload;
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
        const body = parseBody(request.body);
        const pathname = String(body?.pathname ?? '');
        const authorization = verifyAuthorization(
            body?.authorization,
            pathname,
        );

        // issueSignedToken uses Vercel's rotating OIDC credentials when the
        // project is connected to a Blob store, and falls back to the legacy
        // BLOB_READ_WRITE_TOKEN when one is explicitly configured.
        const blobAuth = blobAuthOptions();

        const signedToken = await issueSignedToken({
            ...blobAuth,
            pathname,
            operations: ['put'],
            maximumSizeInBytes: authorization.max_bytes,
            allowedContentTypes: authorization.allowed_content_types,
            validUntil: authorization.expires_at_ms,
        });
        const { presignedUrl } = await presignUrl(signedToken, {
            ...blobAuth,
            operation: 'put',
            pathname,
            access: 'private',
            allowedContentTypes: authorization.allowed_content_types,
            addRandomSuffix: false,
            maximumSizeInBytes: authorization.max_bytes,
            validUntil: authorization.expires_at_ms,
        });

        return response.status(200).json({
            upload_url: presignedUrl,
        });
    } catch (error) {
        console.error(
            'Curriculum Blob upload authorization failed.',
            error instanceof Error ? error.message : 'Unknown error',
        );

        return response.status(400).json({
            error: 'تعذر تجهيز رفع الملف. حاول مرة أخرى.',
        });
    }
}
