<?php

namespace App\Support\Records;

use App\Models\BankAccount;
use App\Support\AppCalendar;
use App\Support\Jalali;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * یک خانهٔ فرم ویرایش.
 *
 * فرم‌های اپ از روی همین تعریف ساخته می‌شوند، پس هر خانه سه چیز را
 * می‌داند: مقدار فعلی را چطور به اپ نشان دهد (مثلاً مبلغ به واحد نمایش)،
 * ورودی را چطور اعتبارسنجی کند، و ورودی را چطور به شکل ذخیره برگرداند.
 */
final class Field
{
    public const MONEY = 'money';

    public const INT = 'int';

    public const DECIMAL = 'decimal';

    public const BAGS = 'bags';

    public const TEXT = 'text';

    public const TEXTAREA = 'textarea';

    public const DATE = 'date';

    public const TIME = 'time';

    public const SELECT = 'select';

    public const BOOL = 'bool';

    public ?string $suffix = null;

    public ?string $help = null;

    public bool $nullable = false;

    public bool $readonly = false;

    public ?float $min = 0;

    public ?float $max = null;

    public array $options = [];

    /** برای خانهٔ «ساعت»: ستونی که تاریخِ روز از آن می‌آید. */
    public ?string $dateFrom = null;

    /** خواندن و نوشتن سفارشی، برای خانه‌هایی که مستقیم یک ستون نیستند. */
    public $reader = null;

    public $writer = null;

    public function __construct(
        public string $key,
        public string $label,
        public string $type,
    ) {}

    public static function money(string $key, string $label = 'مبلغ'): self
    {
        $f = new self($key, $label, self::MONEY);
        $f->suffix = Money::label();

        return $f;
    }

    public static function int(string $key, string $label, ?string $suffix = null): self
    {
        $f = new self($key, $label, self::INT);
        $f->suffix = $suffix;

        return $f;
    }

    public static function decimal(string $key, string $label, ?string $suffix = null): self
    {
        $f = new self($key, $label, self::DECIMAL);
        $f->suffix = $suffix;

        return $f;
    }

    public static function bags(string $key, string $label = 'تعداد کیسه'): self
    {
        $f = new self($key, $label, self::BAGS);
        $f->suffix = 'کیسه';

        return $f;
    }

    public static function text(string $key, string $label): self
    {
        $f = new self($key, $label, self::TEXT);
        $f->min = null;

        return $f;
    }

    public static function note(string $key = 'note', string $label = 'یادداشت'): self
    {
        $f = new self($key, $label, self::TEXTAREA);
        $f->nullable = true;
        $f->min = null;

        return $f;
    }

    public static function date(string $key, string $label = 'تاریخ'): self
    {
        $f = new self($key, $label, self::DATE);
        $f->min = null;

        return $f;
    }

    public static function time(string $key, string $label, string $dateFrom): self
    {
        $f = new self($key, $label, self::TIME);
        $f->min = null;
        $f->dateFrom = $dateFrom;

        return $f;
    }

    /** @param array<string|int, string> $options مقدار ← برچسب */
    public static function select(string $key, string $label, array $options): self
    {
        $f = new self($key, $label, self::SELECT);
        $f->min = null;
        $f->options = collect($options)
            ->map(fn ($l, $v) => ['value' => (string) $v, 'label' => (string) $l])
            ->values()
            ->all();

        return $f;
    }

    public static function bool(string $key, string $label): self
    {
        $f = new self($key, $label, self::BOOL);
        $f->min = null;

        return $f;
    }

    public static function account(string $key = 'bank_account_id', string $label = 'حساب'): self
    {
        $accounts = BankAccount::query()->orderByDesc('is_active')->orderBy('id')->get()
            ->mapWithKeys(fn (BankAccount $a) => [$a->id => $a->title.($a->is_active ? '' : ' (غیرفعال)')])
            ->all();

        return self::select($key, $label, $accounts)->nullable();
    }

    public function nullable(bool $nullable = true): self
    {
        $this->nullable = $nullable;

        return $this;
    }

    public function readonly(bool $readonly = true): self
    {
        $this->readonly = $readonly;

        return $this;
    }

    public function help(?string $help): self
    {
        $this->help = $help;

        return $this;
    }

    public function suffix(?string $suffix): self
    {
        $this->suffix = $suffix;

        return $this;
    }

    public function min(?float $min): self
    {
        $this->min = $min;

        return $this;
    }

    public function max(?float $max): self
    {
        $this->max = $max;

        return $this;
    }

    public function reads(callable $reader): self
    {
        $this->reader = $reader;

        return $this;
    }

    public function writes(callable $writer): self
    {
        $this->writer = $writer;

        return $this;
    }

    /** مقدار خام ستون، پیش از تبدیل برای نمایش. */
    public function raw(Model $record): mixed
    {
        return $this->reader ? ($this->reader)($record) : $record->getAttribute($this->key);
    }

    /** مقداری که فرم اپ با آن پر می‌شود. */
    public function formValue(Model $record): mixed
    {
        $value = $this->raw($record);

        if ($value === null) {
            return null;
        }

        return match ($this->type) {
            self::MONEY => Money::convert($value),
            self::INT => (int) $value,
            self::DECIMAL, self::BAGS => (float) $value,
            self::DATE => Jalali::date($value instanceof Carbon ? $value : Carbon::parse($value)),
            self::TIME => ($value instanceof Carbon ? $value : Carbon::parse($value))
                ->timezone(config('app.timezone'))->format('H:i'),
            self::BOOL => (bool) $value,
            self::SELECT => (string) $value,
            default => (string) $value,
        };
    }

    /** @return array<int, mixed> */
    public function rules(): array
    {
        $rules = [$this->nullable ? 'nullable' : 'required'];

        switch ($this->type) {
            case self::MONEY:
            case self::DECIMAL:
            case self::BAGS:
                $rules[] = 'numeric';
                break;
            case self::INT:
                $rules[] = 'integer';
                break;
            case self::BOOL:
                $rules[] = 'boolean';
                break;
            case self::TIME:
                $rules[] = 'regex:/^\d{1,2}:\d{2}$/';
                break;
            case self::DATE:
                $rules[] = 'string';
                $rules[] = 'max:20';
                break;
            case self::SELECT:
                $rules[] = 'in:'.implode(',', array_map(fn ($o) => $o['value'], $this->options));
                break;
            case self::TEXTAREA:
                $rules[] = 'string';
                $rules[] = 'max:500';
                break;
            default:
                $rules[] = 'string';
                $rules[] = 'max:255';
        }

        if (in_array($this->type, [self::MONEY, self::DECIMAL, self::BAGS, self::INT], true)) {
            if ($this->min !== null) {
                $rules[] = 'min:'.$this->min;
            }
            if ($this->max !== null) {
                $rules[] = 'max:'.$this->max;
            }
        }

        return $rules;
    }

    /** ورودی اپ ← مقداری که در ستون نوشته می‌شود. */
    public function toStorage(mixed $input, Model $record): mixed
    {
        if ($input === null || $input === '') {
            return null;
        }

        return match ($this->type) {
            self::MONEY => Money::toToman($input),
            self::INT => (int) $input,
            self::DECIMAL, self::BAGS => (float) $input,
            self::BOOL => (bool) $input,
            self::DATE => Jalali::parseFlexible((string) $input)?->startOfDay()
                ?? throw new EditRefused('تاریخ «'.$this->label.'» خوانا نیست.', 422),
            self::TIME => $this->timeOn((string) $input, $record),
            default => is_string($input) ? trim($input) : $input,
        };
    }

    private function timeOn(string $input, Model $record): Carbon
    {
        [$h, $m] = array_map('intval', explode(':', Jalali::toLatinDigits($input)));

        if ($h > 23 || $m > 59) {
            throw new EditRefused('ساعت «'.$this->label.'» درست نیست.', 422);
        }

        $day = $record->getAttribute($this->dateFrom);
        $day = $day instanceof Carbon ? $day->copy() : Carbon::parse($day ?? now());

        return Carbon::parse($day->toDateString(), config('app.timezone'))->setTime($h, $m);
    }

    /** آیا مقدار تازه با مقدار فعلی فرق دارد؟ */
    public function differs(mixed $stored, Model $record): bool
    {
        $current = $this->raw($record);

        if ($current === null || $stored === null) {
            return $current !== $stored && ! ($current === '' && $stored === null);
        }

        return match ($this->type) {
            self::MONEY, self::DECIMAL, self::BAGS => abs((float) $current - (float) $stored) > 0.0001,
            self::INT => (int) $current !== (int) $stored,
            self::BOOL => (bool) $current !== (bool) $stored,
            self::DATE => Carbon::parse($current)->toDateString() !== Carbon::parse($stored)->toDateString(),
            self::TIME => Carbon::parse($current)->timezone(config('app.timezone'))->format('Y-m-d H:i')
                !== Carbon::parse($stored)->timezone(config('app.timezone'))->format('Y-m-d H:i'),
            default => (string) $current !== (string) $stored,
        };
    }

    /** @return array<string, mixed> */
    public function describe(Model $record): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'type' => $this->type,
            'value' => $this->formValue($record),
            'display' => $this->display($record),
            'suffix' => $this->suffix,
            'help' => $this->help,
            'nullable' => $this->nullable,
            'readonly' => $this->readonly,
            'min' => $this->min,
            'max' => $this->max,
            'options' => $this->options,
        ];
    }

    /** مقدار فعلی، آمادهٔ خواندن («قبلاً: …»). */
    public function display(Model $record): ?string
    {
        $raw = $this->raw($record);

        if ($raw === null || $raw === '') {
            return null;
        }

        return match ($this->type) {
            self::MONEY => Money::format($raw),
            self::BAGS => rtrim(rtrim(number_format((float) $raw, 2, '.', ''), '0'), '.').' کیسه',
            self::DATE => AppCalendar::date($raw),
            self::TIME => Carbon::parse($raw)->timezone(config('app.timezone'))->format('H:i'),
            self::BOOL => $raw ? 'بله' : 'خیر',
            self::SELECT => collect($this->options)->firstWhere('value', (string) $raw)['label'] ?? (string) $raw,
            default => (string) $raw,
        };
    }
}
