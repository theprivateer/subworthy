<?php

namespace App\Actions;

use App\Models\Filter;
use App\Models\Subscription;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Adds a filter to a subscription: a post whose field matches it is left out of the reader's issues.
 */
class AddFilter
{
    /**
     * @throws ValidationException when the field or operator isn't one the form offers
     */
    public function __invoke(Subscription $subscription, string $field, string $operator, string $pattern): Filter
    {
        validator(
            ['field' => $field, 'operator' => $operator, 'pattern' => $pattern],
            self::rules(),
        )->after(self::regexMustCompile(...))->validate();

        return $subscription->filters()->create([
            'field' => $field,
            'operator' => $operator,
            'pattern' => $pattern,
        ]);
    }

    /**
     * A regex filter that doesn't compile would throw in CreateDailyIssue and stop the reader's daily issue, so it's
     * refused here instead.
     */
    public static function regexMustCompile(Validator $validator, string $operatorKey = 'operator', string $patternKey = 'pattern'): void
    {
        $data = $validator->getData();
        $operator = (string) ($data[$operatorKey] ?? '');
        $pattern = (string) ($data[$patternKey] ?? '');

        if (str_starts_with($operator, 'regex') && $pattern !== '' && @preg_match($pattern, '') === false) {
            $validator->errors()->add($patternKey, 'That isn\'t a valid regular expression. Include its delimiters, such as /sponsored/i.');
        }
    }

    /**
     * PostFilterService reads $post->{$field}, so only the fields offered may be stored.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        return [
            'field' => ['required', 'string', Rule::in(array_keys(Filter::FIELDS))],
            'operator' => ['required', 'string', Rule::in(Filter::OPERATORS)],
            'pattern' => ['required', 'string', 'max:255'],
        ];
    }
}
