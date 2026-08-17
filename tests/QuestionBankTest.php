<?php

declare(strict_types=1);

require_once __DIR__.'/bootstrap.php';

use Vctrs\Plugins\VbDepartureDebrief\Support\QuestionBank;

it('exposes the eight elicitation categories', function () {
    expect(QuestionBank::categories())->toBe([
        'Role Reality',
        'Systems & Access',
        'Relationships',
        'Process & Workarounds',
        'In-Flight Work',
        'Risks & Landmines',
        'Successor Guidance',
        'Candid Feedback',
    ]);
});

it('gives every question a unique, stable key', function () {
    $keys = array_column(QuestionBank::questions(), 'key');
    expect($keys)->toHaveCount(count(array_unique($keys)));
    expect($keys)->each->toMatch('/^[a-z0-9_]+$/');
});

it('freezes the exact key set and presentation order', function () {
    // The class docblock declares these keys STABLE: question_text is copied onto
    // response rows at seed time, so renaming a key silently re-points history.
    // The produced interface also promises questions "in presentation order", so a
    // question appended to the wrong category block is a defect the other cases
    // cannot see. This frozen list is the tripwire for BOTH. Changing it is a
    // deliberate act that must be paired with a data migration.
    expect(array_column(QuestionBank::questions(), 'key'))->toBe([
        // Role Reality
        'role_actual_work',
        'role_invisible_tasks',
        'role_recurring_calendar',
        'role_hardest_part',
        // Systems & Access
        'access_systems',
        'access_shared_accounts',
        'access_physical',
        'access_personal_tools',
        // Relationships
        'rel_key_customers',
        'rel_vendors',
        'rel_internal',
        'rel_history',
        // Process & Workarounds
        'proc_undocumented',
        'proc_why_this_way',
        'proc_workarounds',
        'proc_shortcuts',
        // In-Flight Work
        'work_open_items',
        'work_promises',
        'work_deadlines',
        'work_half_done',
        // Risks & Landmines
        'risk_thirty_days',
        'risk_fragile',
        'risk_compliance',
        'risk_unspoken',
        // Successor Guidance
        'succ_who_takes_what',
        'succ_day_one',
        'succ_first_month',
        'succ_reference_material',
        // Candid Feedback
        'candid_why_leaving',
        'candid_what_would_have_kept',
        'candid_advice_to_management',
        'candid_would_recommend',
    ]);
});

it('assigns every question to a known category', function () {
    $known = QuestionBank::categories();
    foreach (QuestionBank::questions() as $q) {
        expect($q['category'])->toBeIn($known);
        expect(trim($q['text']))->not->toBe('');
    }
});

it('suppresses the candid-feedback questions when the setting is off', function () {
    $with = QuestionBank::questions(true);
    $without = QuestionBank::questions(false);

    expect(count($without))->toBeLessThan(count($with));
    foreach ($without as $q) {
        expect($q['category'])->not->toBe('Candid Feedback');
    }
    // Suppressing that one category changes nothing else.
    $withNonCandid = array_values(array_filter($with, fn ($q) => $q['category'] !== 'Candid Feedback'));
    expect($without)->toBe($withNonCandid);
});

it('covers every category with at least three questions', function () {
    $byCategory = [];
    foreach (QuestionBank::questions() as $q) {
        $byCategory[$q['category']] = ($byCategory[$q['category']] ?? 0) + 1;
    }
    foreach (QuestionBank::categories() as $category) {
        expect($byCategory[$category] ?? 0)
            ->toBeGreaterThanOrEqual(3, "{$category} needs at least three questions");
    }
});
