<?php

namespace App\Support\Records\Types;

use App\Models\DieselDelivery;
use App\Support\AppCalendar;
use App\Support\Money;
use App\Support\Records\Field;
use App\Support\Records\RecordType;
use Illuminate\Database\Eloquent\Model;

class DieselDeliveryType extends RecordType
{
    public static function key(): string
    {
        return 'diesel-delivery';
    }

    public function label(): string
    {
        return 'تحویل گازوئیل';
    }

    public function group(): string
    {
        return 'انبار';
    }

    public function icon(): string
    {
        return 'fuel';
    }

    public function model(): string
    {
        return DieselDelivery::class;
    }

    public function dateColumn(): ?string
    {
        return 'received_on';
    }

    public function fields(Model $record): array
    {
        return [
            Field::date('received_on', 'تاریخ تحویل'),
            Field::decimal('litres', 'مقدار', 'لیتر')->min(0.01),
            Field::money('amount', 'مبلغ')->nullable(),
            Field::text('docket_number', 'شماره حواله')->nullable(),
            Field::note(),
        ];
    }

    public function row(Model $record): array
    {
        return [
            'title' => rtrim(rtrim(number_format((float) $record->litres, 2, '.', ''), '0'), '.').' لیتر گازوئیل',
            'subtitle' => AppCalendar::date($record->received_on).($record->docket_number ? ' · حواله '.$record->docket_number : ''),
            'amount' => (float) $record->amount > 0 ? Money::format($record->amount) : null,
            'tone' => 'out',
        ];
    }

    public function subject(Model $record): string
    {
        return 'تحویل گازوئیل '.AppCalendar::date($record->received_on);
    }
}
