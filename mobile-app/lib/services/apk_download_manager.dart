import 'package:flutter/services.dart';

enum ApkDownloadStatus {
  pending,
  running,
  paused,
  successful,
  failed,
  missing,
}

class ApkDownloadSnapshot {
  const ApkDownloadSnapshot({
    required this.status,
    this.bytesDownloaded = 0,
    this.bytesTotal = -1,
    this.reason = 0,
    this.filePath,
  });

  final ApkDownloadStatus status;
  final int bytesDownloaded;
  final int bytesTotal;
  final int reason;
  final String? filePath;

  factory ApkDownloadSnapshot.fromMap(Map<Object?, Object?>? raw) {
    if (raw == null) {
      return const ApkDownloadSnapshot(status: ApkDownloadStatus.missing);
    }
    final statusStr = '${raw['status'] ?? 'missing'}';
    final status = switch (statusStr) {
      'pending' => ApkDownloadStatus.pending,
      'running' => ApkDownloadStatus.running,
      'paused' => ApkDownloadStatus.paused,
      'successful' => ApkDownloadStatus.successful,
      'failed' => ApkDownloadStatus.failed,
      _ => ApkDownloadStatus.missing,
    };
    return ApkDownloadSnapshot(
      status: status,
      bytesDownloaded: (raw['bytesDownloaded'] as num?)?.toInt() ?? 0,
      bytesTotal: (raw['bytesTotal'] as num?)?.toInt() ?? -1,
      reason: (raw['reason'] as num?)?.toInt() ?? 0,
      filePath: raw['filePath'] as String?,
    );
  }
}

/// رابط دانلود پایدار فایل نصب؛ روی اندروید از DownloadManager سیستم‌عامل استفاده می‌کند.
abstract class ApkDownloader {
  Future<int> startOrAttach({
    required String url,
    required String fileName,
    required String title,
  });

  Future<ApkDownloadSnapshot> query(int downloadId);

  Future<void> cancel(int downloadId);

  Future<String?> getDownloadDir();
}

class PlatformApkDownloader implements ApkDownloader {
  const PlatformApkDownloader();

  static const _channel = MethodChannel('bakery/apk_download');

  @override
  Future<int> startOrAttach({
    required String url,
    required String fileName,
    required String title,
  }) async {
    final id = await _channel.invokeMethod<num>('startOrAttach', {
      'url': url,
      'fileName': fileName,
      'title': title,
    });
    if (id == null) {
      throw PlatformException(
        code: 'enqueue_failed',
        message: 'شناسه دانلود دریافت نشد.',
      );
    }
    return id.toInt();
  }

  @override
  Future<ApkDownloadSnapshot> query(int downloadId) async {
    final raw = await _channel.invokeMethod<Map<Object?, Object?>>('query', {
      'downloadId': downloadId,
    });
    return ApkDownloadSnapshot.fromMap(raw);
  }

  @override
  Future<void> cancel(int downloadId) async {
    await _channel.invokeMethod<void>('cancel', {'downloadId': downloadId});
  }

  @override
  Future<String?> getDownloadDir() =>
      _channel.invokeMethod<String>('getDownloadDir');

  /// روشن نگه داشتن صفحه هنگام دانلود فعال در پیش‌زمینه (بدون اختلال در صورت قفل دستی).
  static Future<void> setKeepScreenOn(bool on) async {
    try {
      await _channel.invokeMethod<void>('setKeepScreenOn', {'on': on});
    } on MissingPluginException {
      // محیط تست یا غیر اندروید
    } on PlatformException {
      // خطای غیرحیاتی
    }
  }
}
