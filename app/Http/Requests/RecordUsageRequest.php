<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class RecordUsageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->attributes->has('merchant');
    }

    /** Validate only the JSON body and the required idempotency request header. */
    public function validationData(): array
    {
        return array_merge($this->json()->all(), [
            'idempotency_key' => $this->headers->all('Idempotency-Key')[0] ?? null,
        ]);
    }

    public function rules(): array
    {
        return [
            'customer_id' => ['bail', 'required', 'integer:strict', 'min:1', 'max:'.PHP_INT_MAX],
            'units' => ['bail', 'required', 'integer:strict', 'min:1', 'max:1000000000'],
            'idempotency_key' => ['required', 'string', 'regex:/\A[A-Za-z0-9._:-]{1,100}\z/'],
            'occurred_at' => ['bail', 'required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (! preg_match('/\A\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/', $value)) {
                    $fail('The occurred_at must be an RFC 3339 timestamp with a timezone.');

                    return;
                }

                try {
                    $date = new DateTimeImmutable($value);
                } catch (\Exception) {
                    $fail('The occurred_at timestamp is invalid.');

                    return;
                }
                $errors = DateTimeImmutable::getLastErrors();
                $utc = CarbonImmutable::instance($date)->utc();
                if ($errors !== false || $utc->year < 1000 || $utc->year > 9999) {
                    $fail('The occurred_at timestamp is invalid.');

                    return;
                }

                if ($utc->gt(CarbonImmutable::now('UTC'))) {
                    $fail('The occurred_at cannot be in the future.');
                }
            }],
        ];
    }

    /** Reject unrecognized fields and ambiguous headers. */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $this->isJson()) {
                $validator->errors()->add('body', 'The request body must be JSON.');
            }
            foreach (array_diff(array_keys($this->json()->all()), ['customer_id', 'units', 'occurred_at']) as $field) {
                $validator->errors()->add('body', "Unexpected request field: {$field}.");
            }
            if (count($this->headers->all('Idempotency-Key')) !== 1) {
                $validator->errors()->add('idempotency_key', 'Exactly one Idempotency-Key header is required.');
            }
        }];
    }
}
