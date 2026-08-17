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
