<?php

namespace App\Support\Records;

use App\Models\Customer;
use App\Models\Supplier;
use App\Models\User;

/** فهرست‌های انتخابی مشترک فرم‌ها. */
final class Options
{
    /** @return array<int, string> */
    public static function customers(?array $types = null): array
    {
        return Customer::query()
            ->when($types, fn ($q) => $q->whereIn('type', $types))
            ->orderByDesc('is_active')->orderBy('name')
            ->pluck('name', 'id')->all();
    }

    /** @return array<int, string> */
    public static function staff(): array
    {
        return User::query()->orderByDesc('is_active')->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @return array<int, string> */
    public static function suppliers(): array
    {
        return Supplier::query()->orderByDesc('is_active')->orderBy('name')->pluck('name', 'id')->all();
    }
}
