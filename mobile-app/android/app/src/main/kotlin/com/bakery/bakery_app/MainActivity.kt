package com.bakery.bakery_app

import android.Manifest
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import android.view.WindowManager
import androidx.core.app.ActivityCompat
import androidx.core.content.ContextCompat
import io.flutter.embedding.android.FlutterFragmentActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodChannel

// اکتیویتی فرگمنت برای احراز هویت بیومتریک حفظ می‌شود.
class MainActivity : FlutterFragmentActivity() {
    private var smsPermissionResult: MethodChannel.Result? = null
    private var shortcutChannel: MethodChannel? = null

    override fun configureFlutterEngine(flutterEngine: FlutterEngine) {
        super.configureFlutterEngine(flutterEngine)
        // میانبر صفحهٔ اصلی (فروش/چانه): کدام میانبر برنامه را باز کرده.
        shortcutChannel = MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "bakery/shortcut")
        shortcutChannel?.setMethodCallHandler { call, result ->
            if (call.method == "getShortcut") {
                result.success(intent?.getStringExtra("shortcut"))
            } else {
                result.notImplemented()
            }
        }
        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "bakery/install_permission")
            .setMethodCallHandler { call, result ->
                if (call.method == "canInstallPackages") {
                    try {
                        result.success(Build.VERSION.SDK_INT < Build.VERSION_CODES.O ||
                            packageManager.canRequestPackageInstalls())
                    } catch (error: SecurityException) {
                        result.error("permission_check_failed", "بررسی اجازه نصب ممکن نشد.", null)
                    }
                } else {
                    result.notImplemented()
                }
            }

        // دانلود پایدار به‌روزرسانی از طریق DownloadManager سیستم‌عامل
        val apkDownloader = ApkDownloadHelper(this)
        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "bakery/apk_download")
            .setMethodCallHandler { call, result ->
                when (call.method) {
                    "startOrAttach" -> {
                        val url = call.argument<String>("url")
                        val fileName = call.argument<String>("fileName")
                        val title = call.argument<String>("title") ?: "به‌روزرسانی مدیریت نانوایی"
                        if (url.isNullOrBlank() || fileName.isNullOrBlank()) {
                            result.error("invalid_args", "آدرس یا نام فایل معتبر نیست.", null)
                        } else {
                            try {
                                result.success(apkDownloader.startOrAttach(url, fileName, title))
                            } catch (e: Exception) {
                                result.error("enqueue_failed", e.message ?: "شروع دانلود ممکن نشد.", null)
                            }
                        }
                    }
                    "query" -> {
                        val id = (call.argument<Number>("downloadId"))?.toLong()
                        if (id == null) {
                            result.error("invalid_args", "شناسه دانلود معتبر نیست.", null)
                        } else {
                            result.success(apkDownloader.query(id))
                        }
                    }
                    "cancel" -> {
                        val id = (call.argument<Number>("downloadId"))?.toLong()
                        if (id != null) {
                            apkDownloader.cancel(id)
                        }
                        result.success(null)
                    }
                    "getDownloadDir" -> result.success(apkDownloader.getDownloadDir())
                    "setKeepScreenOn" -> {
                        val on = call.argument<Boolean>("on") == true
                        runOnUiThread {
                            if (on) {
                                window.addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON)
                            } else {
                                window.clearFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON)
                            }
                        }
                        result.success(null)
                    }
                    else -> result.notImplemented()
                }
            }

        // «پیامک‌های بانکی»: the switch, the permission, and the queue the
        // receiver fills while the app is closed.
        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "bakery/bank_sms")
            .setMethodCallHandler { call, result ->
                when (call.method) {
                    "isEnabled" -> result.success(BankSmsStore.isEnabled(this))
                    "setEnabled" -> {
                        BankSmsStore.setEnabled(this, call.argument<Boolean>("on") == true)
                        result.success(null)
                    }
                    "setSenders" -> {
                        BankSmsStore.setSenders(this, call.argument<List<String>>("senders") ?: emptyList())
                        result.success(null)
                    }
                    "hasPermission" -> result.success(hasSmsPermission())
                    "requestPermission" -> {
                        if (hasSmsPermission()) {
                            result.success(true)
                        } else {
                            smsPermissionResult?.success(false)
                            smsPermissionResult = result
                            ActivityCompat.requestPermissions(
                                this, arrayOf(Manifest.permission.RECEIVE_SMS), SMS_REQUEST)
                        }
                    }
                    "peek" -> result.success(BankSmsStore.peek(this))
                    "remove" -> {
                        BankSmsStore.remove(this, call.argument<List<String>>("ids") ?: emptyList())
                        result.success(null)
                    }
                    else -> result.notImplemented()
                }
            }
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        setIntent(intent)
        val shortcut = intent.getStringExtra("shortcut")
        if (!shortcut.isNullOrBlank()) {
            shortcutChannel?.invokeMethod("onShortcut", shortcut)
        }
    }

    private fun hasSmsPermission() = ContextCompat.checkSelfPermission(
        this, Manifest.permission.RECEIVE_SMS) == PackageManager.PERMISSION_GRANTED

    override fun onRequestPermissionsResult(
        requestCode: Int, permissions: Array<out String>, grantResults: IntArray,
    ) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults)
        if (requestCode == SMS_REQUEST) {
            smsPermissionResult?.success(
                grantResults.isNotEmpty() && grantResults[0] == PackageManager.PERMISSION_GRANTED)
            smsPermissionResult = null
        }
    }

    companion object {
        private const val SMS_REQUEST = 4207
    }
}
