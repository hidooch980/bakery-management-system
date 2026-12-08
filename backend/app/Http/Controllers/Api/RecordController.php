<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\AppCalendar;
use App\Support\Jalali;
use App\Support\Records\AuditPresenter;
use App\Support\Records\EditRefused;
use App\Support\Records\EditSession;
use App\Support\Records\RecordType;
use App\Support\Records\Registry;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * «ویرایش سوابق» در اپ مدیر.
 *
 * یک در برای همهٔ بخش‌ها: هر بخش با یک RecordType تعریف می‌شود و اپ
 * فرم را از روی خانه‌هایی که اینجا می‌فرستیم می‌سازد. ذخیره و حذف همیشه
 * از EditSession می‌گذرد (دلیل، قفل، ماه گذشته، پیش‌نمایش و اثر مالی).
 */
class RecordController extends Controller
{
    use ApiResponse;

    public function hub(): JsonResponse
    {
        $groups = [];

        foreach (Registry::all() as $type) {
            $groups[$type->group()][] = [
                'key' => $type::key(),
                'label' => $type->label(),
                'icon' => $type->icon(),
                'dated' => $type->dateColumn() !== null,
                'can_edit' => $type->canEdit(),
                'can_delete' => $type->canDelete(),
            ];
        }

        $out = [];
        foreach (Registry::GROUPS as $group) {
            if (isset($groups[$group])) {
                $out[] = ['label' => $group, 'types' => $groups[$group]];
            }
        }

        return $this->success([
            'groups' => $out,
            'recent' => AuditLog::query()->latest('id')->limit(5)->get()
                ->map(fn (AuditLog $l) => AuditPresenter::entry($l))->all(),
        ]);
    }

    public function index(Request $request, string $type): JsonResponse
    {
        $records = Registry::get($type);
        $page = $records->listQuery($request)->paginate(40);
        $month = null;

        if ($records->dateColumn() !== null) {
            [$from] = $records->monthRange($request);
            $j = explode('/', Jalali::toLatinDigits(Jalali::date($from)));
            $month = ['value' => $j[0].'/'.$j[1], 'label' => AppCalendar::monthLabel($from)];
        }

        return $this->success([
            'type' => $this->typeInfo($records),
            'month' => $month,
            'items' => collect($page->items())->map(fn ($r) => $records->present($r))->all(),
            'page' => $page->currentPage(),
            'has_more' => $page->hasMorePages(),
        ]);
    }

    public function show(string $type, string $id): JsonResponse
    {
        $records = Registry::get($type);
        $record = $records->find($id);

        return $this->success([
            'type' => $this->typeInfo($records),
            'record' => $records->present($record),
            'subject' => $records->subject($record),
            'fields' => $records->canEdit()
                ? collect($records->fields($record))->map(fn ($f) => $f->describe($record))->values()->all()
                : [],
            'updated_at' => $record->updated_at?->format('Y-m-d H:i:s'),
            'edit_warning' => $records->editWarning($record),
            'delete_warning' => $records->deleteWarning($record),
            'delete_block' => $records->deleteBlock($record),
            'history_count' => AuditLog::query()
                ->where('auditable_type', $record::class)->where('auditable_id', $record->getKey())->count(),
        ]);
    }

    public function update(Request $request, string $type, string $id): JsonResponse
    {
        $records = Registry::get($type);

        return $this->guarded(function () use ($records, $request, $id) {
            $result = (new EditSession($records))->update($records->find($id), $request);

            return $this->success($result, $result['preview'] ? 'پیش‌نمایش ویرایش' : 'ویرایش ذخیره شد.');
        });
    }

    public function destroy(Request $request, string $type, string $id): JsonResponse
    {
        $records = Registry::get($type);

        return $this->guarded(function () use ($records, $request, $id) {
            $result = (new EditSession($records))->destroy($records->find($id), $request);
            $label = $records->deleteLabel();

            return $this->success($result, $result['preview'] ? 'پیش‌نمایش '.$label : $label.' انجام شد.');
        });
    }

    /** تاریخچهٔ تغییرها؛ برای یک رکورد یا همه. */
    public function audit(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['nullable', 'string', 'max:40'],
            'id' => ['nullable', 'integer'],
            'event' => ['nullable', 'in:created,updated,deleted'],
            'days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'user_id' => ['nullable', 'integer'],
        ]);

        $query = AuditLog::query()->latest('id');

        if (! empty($data['type'])) {
            $query->where('auditable_type', Registry::get($data['type'])->model());
            if (! empty($data['id'])) {
                $query->where('auditable_id', $data['id']);
            }
        }
        if (! empty($data['event'])) {
            $query->where('event', $data['event']);
        }
        if (! empty($data['days'])) {
            $query->where('created_at', '>=', now()->subDays((int) $data['days']));
        }
        if (! empty($data['user_id'])) {
            $query->where('user_id', $data['user_id']);
        }

        $page = $query->paginate(30);

        return $this->success([
            'items' => collect($page->items())->map(fn (AuditLog $l) => AuditPresenter::entry($l))->all(),
            'page' => $page->currentPage(),
            'has_more' => $page->hasMorePages(),
        ]);
    }

    private function guarded(callable $work): JsonResponse
    {
        try {
            return $work();
        } catch (EditRefused $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'code' => $e->reasonCode,
                'action' => $e->action,
            ] + $e->extra, $e->status);
        }
    }

    /** @return array<string, mixed> */
    private function typeInfo(RecordType $type): array
    {
        return [
            'key' => $type::key(),
            'label' => $type->label(),
            'group' => $type->group(),
            'dated' => $type->dateColumn() !== null,
            'can_edit' => $type->canEdit(),
            'can_delete' => $type->canDelete(),
            'delete_label' => $type->deleteLabel(),
        ];
    }
}
