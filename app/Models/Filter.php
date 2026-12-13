<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Filter extends Model
{
    use HasFactory;

    /**
     * The post fields a filter can test, with their labels.
     *
     * @var array<string, string>
     */
    public const array FIELDS = ['title' => 'Title', 'body' => 'Body'];

    /**
     * The operators, as stored (PostFilterService turns each into a method name).
     *
     * @var list<string>
     */
    public const array OPERATORS = ['contains', 'equals', 'regex', 'does not contain', 'does not equal', 'regex (no match)'];

    protected $fillable = [
        'subscription_id',
        'field',
        'operator',
        'pattern',
    ];

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }
}
