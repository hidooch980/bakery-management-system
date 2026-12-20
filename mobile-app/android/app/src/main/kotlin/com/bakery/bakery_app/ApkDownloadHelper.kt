package com.bakery.bakery_app

import android.app.DownloadManager
import android.content.Context
import android.net.Uri
import android.os.Environment
import java.io.File

/**
 * دانلود فایل APK از طریق DownloadManager سیستم‌عامل اندروید.
 *
 * دانلود در سرویس سیستمی اجرا می‌شود و با قفل شدن صفحه، رفتن برنامه به پس‌زمینه
 * یا قطع و وصل کوتاه اینترنت از بین نمی‌رود؛ همچنین در مسیر اختصاصی برنامه
 * (getExternalFilesDir) ذخیره می‌شود و روی اندروید ۱۱ تا ۱۵ هیچ مجوز حافظه‌ای
 * نمی‌خواهد.
 */
class ApkDownloadHelper(private val context: Context) {
    private val dm: DownloadManager
        get() = context.getSystemService(Context.DOWNLOAD_SERVICE) as DownloadManager

    private val prefs
        get() = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)

    fun getDownloadDir(): String? =
        context.getExternalFilesDir(Environment.DIRECTORY_DOWNLOADS)?.absolutePath

    fun startOrAttach(url: String, fileName: String, title: String): Long {
        val dir = context.getExternalFilesDir(Environment.DIRECTORY_DOWNLOADS)
            ?: throw IllegalStateException("مسیر دانلود روی دستگاه در دسترس نیست.")
        if (!dir.exists()) dir.mkdirs()

        val target = File(dir, fileName)
        val existingId = prefs.getLong(KEY_ID, -1L)
        val existingUrl = prefs.getString(KEY_URL, null)
        val existingFile = prefs.getString(KEY_FILE_NAME, null)

        if (existingId > 0 && existingUrl == url && existingFile == fileName) {
            val snap = query(existingId)
            val status = snap["status"] as? String
            if (status == "pending" || status == "running" || status == "paused") {
                return existingId
            }
            if (status == "successful" && target.exists() && target.length() > 0) {
                return existingId
            }
            dm.remove(existingId)
        }

        if (target.exists()) {
            target.delete()
        }

        val request = DownloadManager.Request(Uri.parse(url))
            .setTitle(title)
            .setDescription("در حال دانلود نسخه جدید برنامه...")
            .setMimeType("application/vnd.android.package-archive")
            .setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE)
            .setAllowedOverMetered(true)
            .setAllowedOverRoaming(true)
            .setDestinationInExternalFilesDir(
                context,
                Environment.DIRECTORY_DOWNLOADS,
                fileName,
            )

        val id = dm.enqueue(request)
        prefs.edit()
            .putLong(KEY_ID, id)
            .putString(KEY_URL, url)
            .putString(KEY_FILE_NAME, fileName)
            .putString(KEY_FILE_PATH, target.absolutePath)
            .apply()
        return id
    }

    fun query(downloadId: Long): Map<String, Any?> {
        val cursor = dm.query(DownloadManager.Query().setFilterById(downloadId))
            ?: return mapOf("status" to "missing")

        cursor.use {
            if (!it.moveToFirst()) {
                return mapOf("status" to "missing")
            }

            val statusCol = it.getColumnIndex(DownloadManager.COLUMN_STATUS)
            val downloadedCol = it.getColumnIndex(DownloadManager.COLUMN_BYTES_DOWNLOADED_SO_FAR)
            val totalCol = it.getColumnIndex(DownloadManager.COLUMN_TOTAL_SIZE_BYTES)
            val reasonCol = it.getColumnIndex(DownloadManager.COLUMN_REASON)
            val uriCol = it.getColumnIndex(DownloadManager.COLUMN_LOCAL_URI)

            val rawStatus = if (statusCol >= 0) it.getInt(statusCol) else -1
            val status = when (rawStatus) {
                DownloadManager.STATUS_PENDING -> "pending"
                DownloadManager.STATUS_RUNNING -> "running"
                DownloadManager.STATUS_PAUSED -> "paused"
                DownloadManager.STATUS_SUCCESSFUL -> "successful"
                DownloadManager.STATUS_FAILED -> "failed"
                else -> "missing"
            }

            val downloaded = if (downloadedCol >= 0) it.getLong(downloadedCol) else 0L
            val total = if (totalCol >= 0) it.getLong(totalCol) else -1L
            val reason = if (reasonCol >= 0) it.getInt(reasonCol) else 0

            val localUri = if (uriCol >= 0) it.getString(uriCol) else null
            val savedPath = if (prefs.getLong(KEY_ID, -1L) == downloadId) {
                prefs.getString(KEY_FILE_PATH, null)
            } else {
                null
            }
            val filePath = savedPath ?: localUri?.let { uriStr -> Uri.parse(uriStr).path }

            return mapOf(
                "status" to status,
                "bytesDownloaded" to downloaded,
                "bytesTotal" to total,
                "reason" to reason,
                "filePath" to filePath,
            )
        }
    }

    fun cancel(downloadId: Long) {
        dm.remove(downloadId)
        if (prefs.getLong(KEY_ID, -1L) == downloadId) {
            prefs.edit().clear().apply()
        }
    }

    companion object {
        private const val PREFS_NAME = "bakery_apk_download"
        private const val KEY_ID = "download_id"
        private const val KEY_URL = "url"
        private const val KEY_FILE_NAME = "file_name"
        private const val KEY_FILE_PATH = "file_path"
    }
}
