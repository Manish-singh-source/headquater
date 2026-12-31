<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Hides cancelled invoices from every Invoice query by default, so dashboards,
 * totals, invoice generation and payments never count them. Screens that must
 * show cancelled invoices opt out with Invoice::withCancelled().
 */
class ActiveInvoiceScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $builder->where($model->getTable().'.status', '!=', 'cancelled');
    }
}
