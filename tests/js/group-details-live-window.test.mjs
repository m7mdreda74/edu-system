import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');

test('group details tabs stay inside the opened group', () => {
    const page = read('resources/js/Pages/Teacher/GroupWorkspace.vue');

    // No external tab navigation out of the group details.
    assert.doesNotMatch(page, /externalTabs/);
    assert.doesNotMatch(page, /teacher\.groups\.roster\.page/);
    assert.doesNotMatch(page, /route\('teacher\.gradebook'/);
    assert.doesNotMatch(page, /route\('teacher\.live-sessions', \{ from_group/);

    // Internal panels render the server-scoped group data.
    for (const key of ['students', 'gradebook', 'live', 'analytics', 'announcements', 'assessments', 'worksheets']) {
        assert.match(page, new RegExp(`activeView === '${key}'`));
    }
    assert.match(page, /groupPanels\.students/);
    assert.match(page, /groupPanels\.gradebook/);
    assert.match(page, /groupPanels\.liveSessions/);
});

test('live entry opens only inside the one-hour window', () => {
    for (const path of [
        'resources/js/Pages/Teacher/LiveSessions.vue',
        'resources/js/Pages/Student/Dashboard.vue',
        'resources/js/Pages/Student/Schedule.vue',
    ]) {
        const page = read(path);
        assert.match(page, /60 \* 60 \* 1000/);
        assert.match(page, /يُفتح في موعد الحصة/);
        assert.match(page, /انتهت نافذة الدخول/);
        assert.doesNotMatch(page, /15 \* 60 \* 1000/);
    }
});

test('teacher live sessions have subject stage grade track search filters', () => {
    const page = read('resources/js/Pages/Teacher/LiveSessions.vue');

    for (const label of ['المادة', 'المرحلة', 'الصف', 'المسار']) {
        assert.match(page, new RegExp(`aria-label="${label}"`));
    }
    assert.match(page, /sessionSearch/);
    assert.match(page, /filteredSessions/);
});
