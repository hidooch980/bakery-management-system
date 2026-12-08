<?php

namespace App\Support\Records\Types;

use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Support\AppCalendar;
use App\Support\Money;
use App\Support\Records\Field;
use App\Support\Records\Options;
use App\Support\Records\RecordType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * فاکتور خرید. هر قلم جدا ویرایش می‌شود (کیسه یا کیلو، و مبلغ)؛ جمع
 * فاکتور و موجودی انبار را هوک‌های خود قلم و فاکتور هم‌حساب می‌کنند.
 */
class PurchaseType extends RecordType
{
    public static function key(): string
    {
        return 'purchase';
    }

    public function label(): string
    {
        return 'فاکتورهای خرید';
    }

    public function group(): string
    {
        return 'انبار';
    }

    public function icon(): string
    {
        return 'truck';
    }

    public function model(): string
    {
        return Purchase::class;
    }

    public function query(): Builder
    {
        return Purchase::query()->with(['supplier:id,name', 'items.item']);
    }

    public function dateColumn(): ?string
    {
        return 'purchased_on';
    }

    public function fields(Model $record): array
    {
        /** @var Purchase $record */
        $fields = [
            Field::select('supplier_id', 'تأمین‌کننده', Options::suppliers()),
            Field::text('invoice_no', 'شماره فاکتور')->nullable(),
            Field::date('purchased_on', 'تاریخ'),
        ];

        foreach ($record->items as $i => $line) {
            $n = $i + 1;
            $name = $line->label;
            $bagged = ($line->item?->bagWeightKg() ?? 0) > 0;

            $fields[] = ($bagged
                ? Field::bags('line_'.$line->id.'_qty', "قلم {$n}: {$name} — کیسه")
                    ->reads(fn () => $line->bags)
                : Field::decimal('line_'.$line->id.'_qty', "قلم {$n}: {$name} — کیلو", 'کیلو')
                    ->reads(fn () => $line->quantity_kg))
                ->writes(function (Purchase $p, $v) use ($line, $bagged) {
                    $fresh = PurchaseItem::query()->findOrFail($line->id);
                    $fresh->update($bagged ? ['bags' => $v] : ['quantity_kg' => $v, 'bags' => null]);
                });

            $fields[] = Field::money('line_'.$line->id.'_amount', "قلم {$n}: {$name} — مبلغ")
                ->reads(fn () => $line->amount)
                ->writes(function (Purchase $p, $v) use ($line) {
                    // مبلغ تازه، قیمت واحد را از نو می‌سازد.
                    $fresh = PurchaseItem::query()->findOrFail($line->id);
                    $fresh->update(['unit_price' => 0, 'amount' => $v]);
                });
        }

        $fields[] = Field::money('paid_amount', 'پرداخت‌شده هنگام تحویل');
        $fields[] = Field::account('bank_account_id', 'پرداخت از حساب');
        $fields[] = Field::note();

        return $fields;
    }

    public function apply(Model $record, array $values, Request $request): void
    {
        DB::transaction(function () use ($record, $values, $request) {
            parent::apply($record, $values, $request);
            $record->refresh()->refreshTotals();
        });
    }

    public function deleteBlock(Model $record): ?string
    {
        return $record->payments()->exists()
            ? 'این فاکتور پرداخت ثبت‌شده دارد. اول پرداخت‌ها را حذف کنید.'
            : null;
    }

    public function deleteWarning(Model $record): ?string
    {
        return 'کالاهای این فاکتور از موجودی انبار کم می‌شود.';
    }

    public function row(Model $record): array
    {
        $lines = $record->items->map(fn ($l) => $l->label.($l->bags ? ' '.rtrim(rtrim(number_format((float) $l->bags, 2, '.', ''), '0'), '.').' کیسه' : ''))->implode('، ');

        return [
            'title' => ($record->supplier?->name ?? 'خرید').($record->invoice_no ? ' · فاکتور '.$record->invoice_no : ''),
            'subtitle' => AppCalendar::date($record->purchased_on).($lines ? ' · '.$lines : ''),
            'amount' => Money::format($record->amount),
            'tone' => 'out',
        ];
    }

    public function subject(Model $record): string
    {
        return 'فاکتور خرید #'.$record->id;
    }
}
