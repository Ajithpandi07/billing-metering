<?php

namespace App\Billing;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\PlanChange;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final readonly class BillingActor
{
    public function __construct(public int $merchantId, public ?int $customerId, public string $reference) {}

    /** A merchant user has a merchant assignment and no customer assignment. */
    public static function user(User $user): self
    {
        abort_unless($user->merchant_id, 403, 'This login has no billing account.');

        return new self($user->merchant_id, $user->customer_id, 'user:'.$user->id);
    }

    public function merchantOnly(): void
    {
        abort_if($this->customerId !== null, 403, 'Only merchants can perform this action.');
    }

    public function customerOnly(): void
    {
        abort_if($this->customerId === null, 403, 'A customer account is required.');
    }

    public function customers(): Builder
    {
        return Customer::forMerchant($this->merchantId)->where('active', true)
            ->when($this->customerId !== null, fn ($q) => $q->whereKey($this->customerId));
    }

    public function invoices(): Builder
    {
        return Invoice::forMerchant($this->merchantId)
            ->when($this->customerId !== null, fn ($q) => $q->where('customer_id', $this->customerId));
    }

    public function changes(): Builder
    {
        return PlanChange::forMerchant($this->merchantId)
            ->when($this->customerId !== null, fn ($q) => $q->where('customer_id', $this->customerId));
    }
}
