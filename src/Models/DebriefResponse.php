<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbDepartureDebrief\Models;

use App\Plugins\PluginModel;

/**
 * @property string $id
 * @property string $debrief_id
 * @property string $category
 * @property string|null $question_key
 * @property string $question_text
 * @property string $question_source
 * @property string|null $answer_text
 * @property int $sort_order
 */
class DebriefResponse extends PluginModel
{
    protected $table = 'vb_departure_debrief_responses';

    public const SOURCE_BANK = 'bank';

    public const SOURCE_AI = 'ai';

    public const SOURCE_MANUAL = 'manual';

    /** @var array<int, string> */
    public const SAFE_FIELDS = [
        'id', 'tenant_type', 'tenant_id', 'debrief_id',
        'category', 'question_key', 'question_text', 'question_source',
        'answer_text', 'sort_order', 'answered_at', 'answered_by_user_id',
        'created_at', 'updated_at',
    ];

    protected $casts = [
        'sort_order' => 'integer',
        'answered_at' => 'datetime',
    ];
}
