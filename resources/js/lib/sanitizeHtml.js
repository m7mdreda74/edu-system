/**
 * Dependency-free allowlist HTML sanitizer + URL scheme guard.
 *
 * Rich text in this platform is teacher/admin authored and rendered to other
 * users (students in quizzes, teachers in gradebooks), so it must never reach
 * v-html / innerHTML unsanitized. DOMPurify is not in the dependency tree and
 * node_modules is not guaranteed at build time in every environment, so this
 * implements the same contract with DOMParser: parse into an inert document,
 * keep only allowlisted tags/attributes/styles, drop everything else.
 *
 * Rules:
 * - Only formatting tags survive; script/style/iframe/svg/math/form etc. are
 *   dropped together with their contents, unknown tags are unwrapped.
 * - Attributes are allowlisted per tag; every on* handler, id/name (DOM
 *   clobbering), srcset, style expressions etc. are removed.
 * - hrefs go through safeUrl() (https/mailto/tel/relative only).
 * - img src allows https/relative and data:image/(png|jpeg|gif|webp) only
 *   (the editor's local-compression fallback produces data URLs; SVG data
 *   URLs are rejected because they can carry script).
 * - class tokens that could overlay/redress the page (fixed/absolute/inset/
 *   z-index/pointer-events/etc.) are stripped; ordinary typography/table classes
 *   the editor itself emits are kept.
 * - style is rebuilt from an allowlist of presentational properties with
 *   url()/expression()/position values rejected.
 */

const ALLOWED_TAGS = new Set([
    'p', 'br', 'div', 'span', 'strong', 'b', 'em', 'i', 'u', 's', 'strike',
    'sub', 'sup', 'small', 'mark', 'ul', 'ol', 'li', 'a', 'img', 'table',
    'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'caption', 'blockquote',
    'pre', 'code', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'figure',
    'figcaption', 'font',
]);

// Dropped together with their children (active/embedding/form content).
const DROP_WITH_CONTENT = new Set([
    'script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button',
    'textarea', 'select', 'option', 'link', 'meta', 'title', 'noscript', 'svg',
    'math', 'template', 'frame', 'frameset', 'base', 'audio', 'video',
    'source', 'track', 'canvas', 'map', 'area', 'details', 'summary', 'dialog',
]);

const GLOBAL_ATTRS = new Set(['class', 'style', 'dir', 'title', 'lang']);
const TAG_ATTRS = {
    a: new Set(['href', 'target', 'rel']),
    img: new Set(['src', 'alt', 'width', 'height']),
    td: new Set(['colspan', 'rowspan', 'align', 'valign']),
    th: new Set(['colspan', 'rowspan', 'align', 'valign', 'scope']),
    ol: new Set(['start', 'type']),
    li: new Set(['value']),
    font: new Set(['color', 'size', 'face']),
    p: new Set(['align']),
    div: new Set(['align']),
    span: new Set(['align']),
    table: new Set(['align', 'border', 'cellpadding', 'cellspacing']),
};

// Class tokens that can move/overlay/hide content over the host page.
const DANGEROUS_CLASS = /^(fixed|absolute|sticky|static|relative|inset|inset-x|inset-y|top|bottom|left|right|start|end|z|pointer-events|opacity-0|hidden|sr-only|translate|scale|rotate|transform|overflow|w-screen|h-screen|min-h-screen|max-h|modal|navbar|btn|card)(-|$)/;

const ALLOWED_STYLE_PROPS = new Set([
    'color', 'background-color', 'font-size', 'font-weight', 'font-style',
    'font-family', 'text-align', 'text-decoration', 'text-decoration-line',
    'width', 'max-width', 'height', 'max-height', 'margin', 'margin-left',
    'margin-right', 'margin-top', 'margin-bottom', 'margin-inline-start',
    'margin-inline-end', 'padding', 'padding-left', 'padding-right',
    'padding-top', 'padding-bottom', 'display', 'direction', 'line-height',
    'vertical-align', 'border-collapse', 'list-style-type', 'white-space',
    'word-break', 'overflow-wrap',
]);

/**
 * Return the URL if it uses an allowed scheme (https, mailto, tel) or is a
 * same-origin relative reference; otherwise return `fallback` (null default).
 * Use for every settings/notification/user-driven href and redirect.
 */
export function safeUrl(url, fallback = null) {
    if (typeof url !== 'string') return fallback;

    // Strip whitespace/control characters browsers ignore inside schemes
    // (e.g. "java\tscript:") before deciding.
    const cleaned = url.replace(/[\u0000-\u0020\u007f]/g, '');
    if (!cleaned) return fallback;

    // Protocol-relative and backslash tricks can leave the origin.
    if (cleaned.startsWith('//') || cleaned.startsWith('\\\\')) return fallback;

    const scheme = cleaned.match(/^([a-zA-Z][a-zA-Z0-9+.-]*):/);
    if (!scheme) {
        // Relative reference: /path, #frag, ?query, ./x, ../x, plain path.
        return cleaned;
    }

    const name = scheme[1].toLowerCase();
    if (name === 'https' || name === 'mailto' || name === 'tel') {
        return cleaned;
    }

    return fallback;
}

function safeImageSrc(src) {
    if (typeof src !== 'string') return null;
    const cleaned = src.trim();
    if (/^data:image\/(png|jpe?g|gif|webp);base64,[a-z0-9+/=\s]+$/i.test(cleaned)) {
        return cleaned;
    }
    return safeUrl(cleaned);
}

function sanitizeClass(value) {
    return value
        .split(/\s+/)
        .filter((token) => token && !DANGEROUS_CLASS.test(token) && /^[a-zA-Z0-9\-_:\/.\[\]%()]+$/.test(token))
        .join(' ');
}

function sanitizeStyle(value) {
    const kept = [];

    for (const declaration of value.split(';')) {
        const colon = declaration.indexOf(':');
        if (colon === -1) continue;

        const prop = declaration.slice(0, colon).trim().toLowerCase();
        const val = declaration.slice(colon + 1).trim();

        if (!ALLOWED_STYLE_PROPS.has(prop) || !val) continue;
        if (/url\s*\(|expression\s*\(|javascript:|-moz-binding|behavior\s*:/i.test(val)) continue;
        if (prop === 'display' && !/^(block|inline|inline-block|none|table|table-cell|list-item)$/i.test(val)) continue;
        if (!/^[a-zA-Z0-9\s#%.,()\-+/'"]+$/.test(val)) continue;

        kept.push(`${prop}: ${val}`);
    }

    return kept.join('; ');
}

function sanitizeElement(el) {
    const tag = el.tagName.toLowerCase();
    const allowed = TAG_ATTRS[tag] ?? new Set();

    for (const attr of [...el.attributes]) {
        const name = attr.name.toLowerCase();

        if (!GLOBAL_ATTRS.has(name) && !allowed.has(name)) {
            el.removeAttribute(attr.name);
            continue;
        }

        if (name === 'class') {
            const cleaned = sanitizeClass(attr.value);
            if (cleaned) el.setAttribute('class', cleaned);
            else el.removeAttribute('class');
        } else if (name === 'style') {
            const cleaned = sanitizeStyle(attr.value);
            if (cleaned) el.setAttribute('style', cleaned);
            else el.removeAttribute('style');
        } else if (name === 'dir' && !/^(rtl|ltr|auto)$/i.test(attr.value)) {
            el.removeAttribute('dir');
        } else if (name === 'href') {
            const cleaned = safeUrl(attr.value);
            if (cleaned) el.setAttribute('href', cleaned);
            else el.removeAttribute('href');
        } else if (name === 'src') {
            const cleaned = safeImageSrc(attr.value);
            if (cleaned) el.setAttribute('src', cleaned);
            else el.removeAttribute('src');
        } else if (name === 'target') {
            if (attr.value === '_blank') {
                el.setAttribute('rel', 'noopener noreferrer');
            } else {
                el.removeAttribute('target');
            }
        } else if (name === 'rel') {
            el.setAttribute('rel', 'noopener noreferrer');
        } else if (['colspan', 'rowspan', 'start', 'value', 'width', 'height', 'border', 'cellpadding', 'cellspacing'].includes(name)) {
            if (!/^\d{1,4}%?$/.test(attr.value.trim())) el.removeAttribute(name);
        } else if (name === 'color') {
            if (!/^(#[0-9a-f]{3,8}|[a-z]+|rgba?\([\d\s.,%]+\)|hsla?\([\d\s.,%deg]+\))$/i.test(attr.value.trim())) {
                el.removeAttribute('color');
            }
        } else if (name === 'size') {
            if (!/^[1-7]$/.test(attr.value.trim())) el.removeAttribute('size');
        } else if (name === 'face') {
            if (!/^[a-zA-Z0-9\s,'-]+$/.test(attr.value)) el.removeAttribute('face');
        } else if (name === 'align' || name === 'valign' || name === 'scope' || name === 'type') {
            if (!/^[a-zA-Z0-9-]+$/.test(attr.value.trim())) el.removeAttribute(name);
        }
    }

    if (tag === 'img') {
        el.setAttribute('loading', 'lazy');
        el.setAttribute('decoding', 'async');
        if (!el.hasAttribute('alt')) el.setAttribute('alt', '');
    }
}

function cleanNode(node) {
    for (const child of [...node.childNodes]) {
        if (child.nodeType === Node.COMMENT_NODE) {
            child.remove();
            continue;
        }
        if (child.nodeType !== Node.ELEMENT_NODE) continue;

        const tag = child.tagName.toLowerCase();

        if (DROP_WITH_CONTENT.has(tag)) {
            child.remove();
            continue;
        }

        // Clean descendants first so unwrapping keeps sanitized children.
        cleanNode(child);

        if (!ALLOWED_TAGS.has(tag)) {
            child.replaceWith(...child.childNodes);
            continue;
        }

        sanitizeElement(child);
    }
}

/**
 * Sanitize teacher/admin-authored rich text for display. Returns '' for
 * empty/non-string input. Safe to bind with v-html (see SafeHtml.vue).
 */
export function sanitizeHtml(html) {
    if (typeof html !== 'string' || html.trim() === '') return '';
    if (typeof DOMParser === 'undefined') {
        // No DOM (SSR/tests): never emit raw markup.
        return html.replace(/<[^>]*>/g, '');
    }

    const doc = new DOMParser().parseFromString(html, 'text/html');
    cleanNode(doc.body);
    return doc.body.innerHTML;
}
