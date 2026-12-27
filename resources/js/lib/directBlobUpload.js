import axios from 'axios';

/**
 * Direct browser-to-Blob upload through the presigned-URL flow.
 *
 * Contract (api/blob-upload.js):
 *   1. POST authorizeUrl  -> { authorization, pathname, ... }
 *   2. POST handleUrl { pathname, authorization } -> { upload_url }
 *   3. PUT upload_url with the file body -> Blob JSON { url, pathname }
 *
 * The @vercel/blob/client SDK protocol (blob.generate-client-token +
 * clientPayload) is NOT supported by the handle endpoint; do not use it.
 */
export async function uploadDirectToBlob({
    authorizeUrl,
    handleUrl = '/api/blob-upload',
    authorizePayload = {},
    file,
    http = axios,
    fetchImpl = globalThis.fetch,
}) {
    const { data: auth } = await http.post(authorizeUrl, authorizePayload);
    const pathname = auth?.pathname ?? authorizePayload.pathname;

    if (!auth?.authorization || !pathname) {
        throw new Error('Upload authorization response is invalid.');
    }

    const { data: presigned } = await http.post(handleUrl, {
        pathname,
        authorization: auth.authorization,
    });

    if (!presigned?.upload_url) {
        throw new Error('Presigned upload URL response is invalid.');
    }

    const uploadResponse = await fetchImpl(presigned.upload_url, {
        method: 'PUT',
        body: file,
    });

    if (!uploadResponse.ok) {
        throw new Error('Blob upload failed.');
    }

    const blob = await uploadResponse.json();

    if (!blob?.url || !blob?.pathname) {
        throw new Error('Blob upload returned an invalid response.');
    }

    return blob;
}

export function fileExtension(file) {
    return (String(file?.name ?? '').split('.').pop() || '').toLowerCase();
}

/** Resolve the MIME type the authorize endpoint expects for a file. */
export function contentTypeForFile(file, mimeByExtension) {
    const extension = fileExtension(file);
    return mimeByExtension[extension] ?? file?.type ?? '';
}

/** First Arabic server message from an axios/Inertia-style error, if any. */
export function directUploadErrorMessage(error, fallback = 'تعذر رفع الملف. حاول مرة أخرى.') {
    const validationErrors = error?.response?.data?.errors;
    const firstValidationError = validationErrors
        ? Object.values(validationErrors).flat()[0]
        : null;

    return firstValidationError
        ?? error?.response?.data?.message
        ?? error?.response?.data?.error
        ?? fallback;
}
