<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\DuplicateRecord;
use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\Income;
use App\Support\Jalali;
use App\Support\Money;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class IncomeController extends Controller
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $from = Jalali::parseFlexible($request->query('from'));
        $until = Jalali::parseFlexible($request->query('until'));

        $incomes = Income::query()
            ->with(['user:id,name', 'customer:id,name'])
            ->when($from, fn ($q) => $q->whereDate('received_on', '>=', $from))
            ->when($until, fn ($q) => $q->whereDate('received_on', '<=', $until))
            ->when($request->query('category'), fn ($q, $c) => $q->where('category', $c))
            ->latest('received_on')
            ->get();

        return $this->success([
            'incomes' => $incomes->map(fn ($i) => $this->present($i))->values(),
            'summary' => [
                'count' => $incomes->count(),
                'total' => Money::convert($incomes->sum('amount')),
                'total_formatted' => Money::format($incomes->sum('amount')),
                'by_category' => $incomes->groupBy('category')->map(fn ($g) => [
                    'label' => Income::CATEGORIES[$g->first()->category] ?? '',
                    'count' => $g->count(),
                    'total' => Money::convert($g->sum('amount')),
                ]),
                'currency' => Money::currency(),
                'currency_label' => Money::label(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);

        // «بجز مبلغ کارتخوان همه برن همین حساب، همه مدل درامدها.»
        //
        // Money in lands in the drawer unless an account is named, and
        // naming one is how «این کارتخوانی بود» is said. It used to
        // default to the bank, on an assumption written before the shop
        // had a drawer at all — so every cash payment the owner recorded
        // here was booked as having reached an account it never touched.
        //
        // Bread sales already work this way and are left alone: a card
        // line names the bank as it is recorded, and a cash line names
        // nothing because the money is still in the seller's pocket until
        // the handover puts it in the drawer. Giving those a drawer
        // fallback here would bank the same notes twice.
        //
        // The bank is the fallback's fallback. A shop with no drawer
        // flagged should not lose the income over a missing tick.
        $byCard = (bool) ($data['by_card'] ?? false);
        unset($data['by_card']);
        $force = $data['force'] ?? false;
        unset($data['force']);

        // Nothing rather than the drawer when the shop has no card
        // account: card money sitting in the till is a figure that looks
        // right and is not, and the issues page names that shop already.
        if ($byCard && ! array_key_exists('bank_account_id', $data)) {
            $data['bank_account_id'] = BankAccount::cardAccount()?->id;
        }

        if (! array_key_exists('bank_account_id', $data)) {
            $data['bank_account_id'] = BankAccount::cashBox()?->id
                ?? BankAccount::defaultAccount()?->id;
        }

        try {
            $income = DB::transaction(function () use ($data, $request, $force) {
                $income = Income::create($data + ['user_id' => $request->user()->id]);

                // Written and checked together: a row that committed first
                // and removed itself afterwards would leave a created-and-
                // deleted pair in the audit trail for money never taken,
                // and two identical submissions arriving at once would
                // refuse each other and keep neither.
                if (! $force && $twin = $income->twin()) {
                    throw new DuplicateRecord($twin);
                }

                return $income;
            });
        } catch (DuplicateRecord $e) {
            return response()->json([
                'success' => false,
                'message' => 'همین درآمد امروز یک بار ثبت شده: '.$e->twin->describe()
                    .'. اگر واقعاً دو بار دریافت شده، دوباره با تأیید ثبت کنید.',
                'data' => ['duplicate_of' => $e->twin->getKey()],
            ], 409);
        }

        return $this->success($this->present($income), 'درآمد ثبت شد.', 201);
    }

    public function update(Request $request, Income $income): JsonResponse
    {
        $data = $this->validated($request);
        unset($data['force']);

        // «کارتخوان بود» در اصلاح هم معنا دارد: اپ حساب انتخاب نمی‌کند،
        // پس بدون این، تغییر نقد به کارت (یا برعکس) بی‌صدا دور ریخته می‌شد.
        if (array_key_exists('by_card', $data) && ! $request->filled('bank_account_id')) {
            $card = BankAccount::cardAccount();
            if ($data['by_card']) {
                $data['bank_account_id'] = $card?->id ?? $income->bank_account_id;
            } elseif ($card && $income->bank_account_id === $card->id) {
                $data['bank_account_id'] = BankAccount::cashBox()?->id ?? BankAccount::defaultAccount()?->id;
            }
        }
        unset($data['by_card']);

        $income->update($data);

        return $this->success($this->present($income->fresh()), 'درآمد به‌روزرسانی شد.');
    }

    public function destroy(Income $income): JsonResponse
    {
        $income->delete();

        return $this->success(null, 'درآمد حذف شد.');
    }

    public function categories(): JsonResponse
    {
        return $this->success(collect(Income::CATEGORIES)
            ->map(fn ($label, $key) => ['key' => $key, 'label' => $label])
            ->values());
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'category' => ['required', 'in:'.implode(',', array_keys(Income::CATEGORIES))],
            'title' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'min:0'],
            'received_on' => ['nullable', 'string'],
            'customer_id' => ['nullable', 'exists:customers,id'],
            'bank_account_id' => ['nullable', 'exists:bank_accounts,id'],
            // How the phone says «این کارتخوانی بود». It has no account
            // picker and should not grow one — the owner knows whether the
            // money came through the reader, not which row in a table it
            // belongs to.
            'by_card' => ['sometimes', 'boolean'],
            // «بله، واقعاً دو بار گرفتیم.» How the second attempt says the
            // named twin was read and this really is separate money.
            'force' => ['sometimes', 'boolean'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        // Amounts arrive in the display unit and are stored as Toman.
        $data['amount'] = Money::toToman($data['amount']);

        $data['received_on'] = Jalali::parseFlexible($data['received_on'] ?? null)
            ?? now();

        return $data;
    }

    private function present(Income $income): array
    {
        return array_merge($income->toArray(), [
            'amount' => Money::convert($income->amount),
            'amount_formatted' => $income->amount_formatted,
            'category_label' => $income->category_label,
            'received_on_display' => $income->received_on_display,
        ]);
    }
}
