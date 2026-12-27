import 'offline_queue.dart';

/// قرارداد همگام‌سازی آفلاین (۵٫۵۶):
/// POST /offline/sync {items:[{uuid,type,payload,created_at}]}
/// و پاسخ برای هر مورد وضعیت جدا دارد.
///
/// صف قدیمی گوشی «مسیر + بدنه» نگه می‌دارد؛ این فایل همان را به شکل
/// قرارداد تازه برمی‌گرداند تا فروش و چانه‌ای که آفلاین ثبت شده‌اند با
/// همان نام (uuid) برسند و دوبار ثبت نشوند. بقیهٔ نوشتن‌ها (خمیر، هزینه،
/// حضور…) مسیر مستقیم خودشان را می‌روند و دست نخورده‌اند.

/// حداکثر تعداد موارد در هر درخواست /offline/sync (هم‌تراز با سقف ۲۰۰ سرور).
const int maxOfflineSyncBatchSize = 200;

/// تقسیم یک فهرست همگام‌سازی به دسته‌های حداکثر [maxSize] تایی به همان ترتیب.
List<List<T>> chunkSyncBatch<T>(
  List<T> items, {
  int maxSize = maxOfflineSyncBatchSize,
}) {
  assert(maxSize > 0);
  if (items.isEmpty) return const [];
  final chunks = <List<T>>[];
  for (var i = 0; i < items.length; i += maxSize) {
    final end = (i + maxSize) > items.length ? items.length : i + maxSize;
    chunks.add(items.sublist(i, end));
  }
  return chunks;
}

/// مسیر صف → نوع قرارداد؛ null یعنی این مورد دسته‌ای فرستاده نمی‌شود.
String? syncTypeForPath(String path) => switch (path) {
      '/sales' => 'sale',
      '/chane-entries' => 'chane',
      '/offline/sync' => null, // نوع داخل بدنه است
      _ => null,
    };

/// آیا این مورد صف از راه /offline/sync می‌رود؟
bool isSyncItem(QueuedRequest item) =>
    item.path == '/offline/sync' || syncTypeForPath(item.path) != null;

/// یک مورد صف به شکل قرارداد.
Map<String, dynamic> syncItemJson(QueuedRequest item) {
  if (item.path == '/offline/sync') {
    return {
      'uuid': item.id,
      'type': '${item.body['type'] ?? 'unknown'}',
      'payload': (item.body['payload'] as Map?)?.cast<String, dynamic>() ??
          const <String, dynamic>{},
      'created_at': item.createdAt.toIso8601String(),
      'client_created_at': item.createdAt.toIso8601String(),
    };
  }
  return {
    'uuid': item.id,
    'type': syncTypeForPath(item.path),
    'payload': item.body,
    'created_at': item.createdAt.toIso8601String(),
    'client_created_at': item.createdAt.toIso8601String(),
  };
}

enum SyncItemOutcome { sent, conflict, waiting }

/// وضعیت یک مورد از پاسخ سرور.
class SyncItemResult {
  const SyncItemResult(this.uuid, this.outcome, [this.message]);

  final String uuid;
  final SyncItemOutcome outcome;
  final String? message;
}

/// پاسخ دسته‌ای را می‌خواند. شکل‌های پذیرفته:
/// data:{results:[{uuid,status,message}]}، data:[…]، {items:[…]}.
/// اگر سرور هیچ وضعیت جداگانه‌ای نفرستاد، کل دسته رسیده حساب می‌شود؛
/// موردی که وضعیتش نیامده در صف می‌ماند تا گم نشود.
List<SyncItemResult> parseSyncResults(
  Map<String, dynamic> body,
  List<QueuedRequest> sent,
) {
  final data = body['data'];
  final raw = switch (data) {
    List() => data,
    Map() => data['results'] ?? data['items'],
    _ => body['results'] ?? body['items'],
  };

  if (raw is! List || raw.isEmpty) {
    return [
      for (final item in sent) SyncItemResult(item.id, SyncItemOutcome.sent),
    ];
  }

  final byUuid = <String, SyncItemResult>{};
  for (final row in raw) {
    if (row is! Map) continue;
    final uuid = '${row['uuid'] ?? row['id'] ?? ''}';
    if (uuid.isEmpty) continue;
    final status = '${row['status'] ?? ''}'.toLowerCase();
    final message = row['message'] as String? ?? row['reason'] as String?;
    byUuid[uuid] = SyncItemResult(
      uuid,
      switch (status) {
        'ok' ||
        'accepted' ||
        'synced' ||
        'created' ||
        'duplicate' ||
        'done' =>
          SyncItemOutcome.sent,
        'conflict' ||
        'rejected' ||
        'error' ||
        'failed' ||
        'invalid' =>
          SyncItemOutcome.conflict,
        _ => SyncItemOutcome.waiting,
      },
      message,
    );
  }

  return [
    for (final item in sent)
      byUuid[item.id] ??
          SyncItemResult(item.id, SyncItemOutcome.waiting,
              'سرور برای این مورد وضعیتی نفرستاد.'),
  ];
}
