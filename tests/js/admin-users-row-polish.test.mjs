import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const users = readFileSync(
    new URL('../../resources/js/Pages/Admin/Users.vue', import.meta.url),
    'utf8',
);

test('teacher assignment chips fold behind a +N toggle instead of stretching the row', () => {
    assert.match(users, /const ASSIGNMENT_CHIP_LIMIT = 4;/);
    assert.match(users, /v-for="assign in visibleTeacherAssignments\(user\)"/);
    assert.match(users, /hiddenAssignmentCount\(user\)/);
    assert.match(users, /toggleAssignmentRow\(user\.id\)/);
    // Expanding shows every assignment; nothing is dropped from the page.
    assert.match(users, /expandedAssignmentRows\.value\.has\(user\.id\)\s*\?\s*assignments/);
});

test('intro-video button aria-label is a bound Arabic label, not a raw key', () => {
    assert.match(users, /:aria-label="user\.intro_video_url \? 'فيديو تعريفي مضاف/);
    assert.doesNotMatch(users, /(?<!:)aria-label="user\.intro_video_url/);
});
