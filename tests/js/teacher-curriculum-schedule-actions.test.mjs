import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const readPage = (name) =>
    readFileSync(new URL(`../../resources/js/Pages/Teacher/${name}`, import.meta.url), 'utf8');

test('curriculum hides the skeleton create button when units already exist', () => {
    const page = readPage('Curriculum.vue');

    // Existing structure is detected from the units prop (scoped by the
    // controller to the current assignment and active term).
    assert.match(page, /const hasExistingStructure = computed\(\(\) => props\.units\.length > 0\);/);

    // The button is removed from the DOM entirely, not merely disabled.
    assert.match(page, /<div v-if="terms\.length && !hasExistingStructure" class="shrink-0">/);
    assert.match(page, /\+ إنشاء هيكل الفصل/);

    // The generator itself stays available for a term without units.
    assert.match(page, /route\('teacher\.curriculum\.skeleton', props\.assignment\.id\)/);
    assert.match(page, /v-if="showSkeleton && terms\.length && !hasExistingStructure"/);
});

test('teaching schedule offers no group creation, groups page still does', () => {
    const schedule = readPage('TeachingSchedule.vue');

    assert.doesNotMatch(schedule, /أنشئ مجموعة/);
    assert.doesNotMatch(schedule, /\+ إنشاء مجموعة جديدة/);
    assert.doesNotMatch(schedule, /إنشاء مجموعة أو برايفت جديد/);
    assert.doesNotMatch(schedule, /createGroupForm|createGroupModalOpen|openCreateGroupModalFromBar|submitCreateGroup|newGroupBar/);
    assert.doesNotMatch(schedule, /teacher\.groups\.store/);
    assert.doesNotMatch(schedule, /أو أنشئ مجموعة جديدة من الأعلى/);

    // Scheduling existing groups is untouched.
    assert.match(schedule, /تحديد مواعيد مجموعة \/ برايفت \/ حصة مجانية/);

    // Group creation remains available from the groups page.
    const groups = readPage('Groups.vue');
    assert.match(groups, /createGroupForm\.post\(route\('teacher\.groups\.store'\)/);
});
