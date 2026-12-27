/**
 * Arabic count + relative-time phrasing.
 *
 * Arabic counted nouns change form with the number:
 *   1 مادة · مادتان (2) · 3–10 مواد · 11+ مادة
 * Writing "{{ n }} مادة" for every n produces "7 مادة" / "3 عملية".
 * countLabel() keeps the numeral (badges/stats need it) and picks the
 * correct noun form. Unknown nouns fall back to the given form unchanged.
 */

// noun -> [singular, dual, few (3–10), many (11+)]
const NOUN_FORMS = {
    'مادة': ['مادة', 'مادتان', 'مواد', 'مادة'],
    'مواد': ['مادة', 'مادتان', 'مواد', 'مادة'],
    'مجموعة': ['مجموعة', 'مجموعتان', 'مجموعات', 'مجموعة'],
    'معلم': ['معلم', 'معلمان', 'معلمون', 'معلمًا'],
    'طالب': ['طالب', 'طالبان', 'طلاب', 'طالبًا'],
    'حصة': ['حصة', 'حصتان', 'حصص', 'حصة'],
    'درس': ['درس', 'درسان', 'دروس', 'درسًا'],
    'وحدة': ['وحدة', 'وحدتان', 'وحدات', 'وحدة'],
    'سؤال': ['سؤال', 'سؤالان', 'أسئلة', 'سؤالًا'],
    'عملية': ['عملية', 'عمليتان', 'عمليات', 'عملية'],
    'يوم': ['يوم', 'يومان', 'أيام', 'يومًا'],
    'دقيقة': ['دقيقة', 'دقيقتان', 'دقائق', 'دقيقة'],
    'ساعة': ['ساعة', 'ساعتان', 'ساعات', 'ساعة'],
    'تقييم': ['تقييم', 'تقييمان', 'تقييمات', 'تقييمًا'],
    'اختبار': ['اختبار', 'اختباران', 'اختبارات', 'اختبارًا'],
    'نتيجة': ['نتيجة', 'نتيجتان', 'نتائج', 'نتيجة'],
    'إشعار': ['إشعار', 'إشعاران', 'إشعارات', 'إشعارًا'],
    'رسالة': ['رسالة', 'رسالتان', 'رسائل', 'رسالة'],
    'محادثة': ['محادثة', 'محادثتان', 'محادثات', 'محادثة'],
    'نقطة': ['نقطة', 'نقطتان', 'نقاط', 'نقطة'],
    'كوبون': ['كوبون', 'كوبونان', 'كوبونات', 'كوبونًا'],
    'تصفية': ['تصفية', 'تصفيتان', 'تصفيات', 'تصفية'],
    'عملية دفع': ['عملية دفع', 'عمليتا دفع', 'عمليات دفع', 'عملية دفع'],
    'سجل حضور': ['سجل حضور', 'سجلا حضور', 'سجلات حضور', 'سجل حضور'],
};

/** Correct noun form for a count, without the numeral. */
export function arabicNoun(count, noun) {
    const forms = NOUN_FORMS[noun];
    if (!forms) return noun;

    const n = Math.abs(Math.trunc(Number(count) || 0));
    if (n === 1) return forms[0];
    if (n === 2) return forms[1];
    if (n >= 3 && n <= 10) return forms[2];
    return forms[3];
}

/** "7 مواد" / "13 مجموعة" / "3 عمليات" — numeral + correctly-formed noun. */
export function countLabel(count, noun) {
    const n = Number(count) || 0;
    return `${n} ${arabicNoun(n, noun)}`;
}

/**
 * "منذ 10 أيام" instead of "منذ 10 يوم". Accepts a Date, timestamp or
 * date string; returns '' for unparseable input.
 */
export function arabicRelativeTime(value) {
    const date = value instanceof Date ? value : new Date(value);
    if (Number.isNaN(date.getTime())) return '';

    const diffMs = Date.now() - date.getTime();
    if (diffMs < 60_000) return 'الآن';

    const minutes = Math.floor(diffMs / 60_000);
    if (minutes < 60) return `منذ ${countLabel(minutes, 'دقيقة')}`;

    const hours = Math.floor(minutes / 60);
    if (hours < 24) return `منذ ${countLabel(hours, 'ساعة')}`;

    const days = Math.floor(hours / 24);
    if (days < 30) return `منذ ${countLabel(days, 'يوم')}`;

    const months = Math.floor(days / 30);
    if (months < 12) return `منذ ${months} ${months >= 3 && months <= 10 ? 'أشهر' : 'شهر'}`;

    const years = Math.floor(months / 12);
    return `منذ ${years} ${years >= 3 && years <= 10 ? 'سنوات' : 'سنة'}`;
}

/**
 * Laravel paginator labels arrive as HTML ("&laquo; السابق"). Render them
 * as plain text instead of v-html: strip tags, decode the few entities
 * Laravel emits.
 */
export function paginationLabel(label) {
    return String(label ?? '')
        .replace(/<[^>]*>/g, '')
        .replace(/&laquo;/g, '«')
        .replace(/&raquo;/g, '»')
        .replace(/&hellip;/g, '…')
        .replace(/&amp;/g, '&')
        .trim();
}
