<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Support;

/**
 * The static baseline elicitation set. Pure data, no DB access.
 *
 * Keys are STABLE: question_text is copied onto each response row at seed
 * time, so revising the wording here never rewrites the meaning of an
 * interview already conducted. Never reuse or repurpose a retired key.
 */
final class QuestionBank
{
    public const CANDID_FEEDBACK = 'Candid Feedback';

    /** @return array<int, string> */
    public static function categories(): array
    {
        return [
            'Role Reality',
            'Systems & Access',
            'Relationships',
            'Process & Workarounds',
            'In-Flight Work',
            'Risks & Landmines',
            'Successor Guidance',
            self::CANDID_FEEDBACK,
        ];
    }

    /**
     * @return array<int, array{key: string, category: string, text: string}>
     */
    public static function questions(bool $includeCandidFeedback = true): array
    {
        $all = self::all();

        if ($includeCandidFeedback) {
            return $all;
        }

        return array_values(array_filter(
            $all,
            fn (array $q): bool => $q['category'] !== self::CANDID_FEEDBACK,
        ));
    }

    /** @return array<int, array{key: string, category: string, text: string}> */
    private static function all(): array
    {
        return [
            ['key' => 'role_actual_work', 'category' => 'Role Reality', 'text' => 'Walk me through a normal week. What did you actually spend your time on, as opposed to what the job description says?'],
            ['key' => 'role_invisible_tasks', 'category' => 'Role Reality', 'text' => 'What do you do that nobody else here knows you do?'],
            ['key' => 'role_recurring_calendar', 'category' => 'Role Reality', 'text' => 'What has to happen on a schedule — daily, weekly, monthly, at month-end — that will simply stop when you leave?'],
            ['key' => 'role_hardest_part', 'category' => 'Role Reality', 'text' => 'What was the hardest part of this job to learn, and how long did it take you?'],

            ['key' => 'access_systems', 'category' => 'Systems & Access', 'text' => 'List every system, portal, and tool you sign into for work — including the ones IT never set up for you.'],
            ['key' => 'access_shared_accounts', 'category' => 'Systems & Access', 'text' => 'Which shared mailboxes, group logins, or vendor portals are you the effective owner of?'],
            ['key' => 'access_physical', 'category' => 'Systems & Access', 'text' => 'What physical keys, fobs, codes, or equipment are in your possession?'],
            ['key' => 'access_personal_tools', 'category' => 'Systems & Access', 'text' => 'Do you keep any work records in a personal spreadsheet, notebook, or phone that should be handed over?'],

            ['key' => 'rel_key_customers', 'category' => 'Relationships', 'text' => 'Who are the customers who ask for you by name, and what should their next contact know about them?'],
            ['key' => 'rel_vendors', 'category' => 'Relationships', 'text' => 'Which vendor or OEM reps do you deal with directly? Who is genuinely helpful and who needs escalating?'],
            ['key' => 'rel_internal', 'category' => 'Relationships', 'text' => 'Inside the store, who do you rely on to get things unstuck, and for what?'],
            ['key' => 'rel_history', 'category' => 'Relationships', 'text' => 'Is there history with any account — a past dispute, a favour owed, a promise made — that someone taking over would not find in the system?'],

            ['key' => 'proc_undocumented', 'category' => 'Process & Workarounds', 'text' => 'What steps do you follow that are not written down anywhere?'],
            ['key' => 'proc_why_this_way', 'category' => 'Process & Workarounds', 'text' => 'What is something we always do a particular way, where you know the reason and most people do not?'],
            ['key' => 'proc_workarounds', 'category' => 'Process & Workarounds', 'text' => 'What workarounds do you use because a system or process does not do what it should?'],
            ['key' => 'proc_shortcuts', 'category' => 'Process & Workarounds', 'text' => 'What shortcut or trick did you figure out that saves real time?'],

            ['key' => 'work_open_items', 'category' => 'In-Flight Work', 'text' => 'What is open on your desk right now, and what is the next action on each?'],
            ['key' => 'work_promises', 'category' => 'In-Flight Work', 'text' => 'What have you promised anyone — customer, vendor, colleague — that has not been delivered yet?'],
            ['key' => 'work_deadlines', 'category' => 'In-Flight Work', 'text' => 'What deadlines fall in the next 90 days that you were tracking?'],
            ['key' => 'work_half_done', 'category' => 'In-Flight Work', 'text' => 'What did you start and not finish that someone should either pick up or formally kill?'],

            ['key' => 'risk_thirty_days', 'category' => 'Risks & Landmines', 'text' => 'If nobody picks up your work at all, what breaks first — and roughly when?'],
            ['key' => 'risk_fragile', 'category' => 'Risks & Landmines', 'text' => 'What is fragile, held together with tape, or dependent on one person or one machine?'],
            ['key' => 'risk_compliance', 'category' => 'Risks & Landmines', 'text' => 'Is there anything with a compliance, licensing, warranty, or audit deadline attached that you own?'],
            ['key' => 'risk_unspoken', 'category' => 'Risks & Landmines', 'text' => 'What problem does everyone know about but nobody has written down?'],

            ['key' => 'succ_who_takes_what', 'category' => 'Successor Guidance', 'text' => 'If you had to split your job across the people who are staying, who should take which part?'],
            ['key' => 'succ_day_one', 'category' => 'Successor Guidance', 'text' => 'What would you tell your replacement on their first morning?'],
            ['key' => 'succ_first_month', 'category' => 'Successor Guidance', 'text' => 'What should they NOT change in their first month, and why?'],
            ['key' => 'succ_reference_material', 'category' => 'Successor Guidance', 'text' => 'Where are your notes, templates, and reference material, and what should they read first?'],

            ['key' => 'candid_why_leaving', 'category' => self::CANDID_FEEDBACK, 'text' => 'What is the honest reason you decided to leave?'],
            ['key' => 'candid_what_would_have_kept', 'category' => self::CANDID_FEEDBACK, 'text' => 'What would have kept you here?'],
            ['key' => 'candid_advice_to_management', 'category' => self::CANDID_FEEDBACK, 'text' => 'What should management know that people do not feel able to say?'],
            ['key' => 'candid_would_recommend', 'category' => self::CANDID_FEEDBACK, 'text' => 'Would you recommend working here to someone you like? Why or why not?'],
        ];
    }
}
