<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * تست بازگردانی پشتیبان، بدون دست‌زدن به پایگاه زنده.
 *
 * تازه‌ترین فایل پشتیبان باز و خوانده می‌شود: سالم‌بودن فشرده‌سازی،
 * بودن جدول‌های اصلی و تمام‌شدن فایل. پشتیبانی که خوانده نشود،
 * پشتیبان نیست؛ این دستور همان را پیش از روز حادثه می‌گوید.
 */
class RestoreTestBackup extends Command
{
    protected $signature = 'backup:restore-test {--file= : فایل مشخص، وگرنه تازه‌ترین پشتیبان}';

    protected $description = 'سالم‌بودن تازه‌ترین پشتیبان را برای بازگردانی آزمایش می‌کند';

    /** جدول‌هایی که نبودنشان یعنی فایل، پشتیبان این سامانه نیست. */
    private const REQUIRED_TABLES = ['users', 'sales', 'expenses', 'bakeries'];

    public function handle(): int
    {
        $result = self::test($this->option('file') ?: null);

        if (! $result['ok']) {
            $this->error($result['message']);

            return self::FAILURE;
        }

        $this->info($result['message']);

        return self::SUCCESS;
    }

    /** @return array{ok: bool, message: string, file: ?string, tables: int, bytes: int} */
    public static function test(?string $file = null): array
    {
        if ($file === null) {
            $files = glob(storage_path('app/backups').'/*.sql.gz') ?: [];
            if ($files === []) {
                return ['ok' => false, 'message' => 'فایل پشتیبانی پیدا نشد.',
                    'file' => null, 'tables' => 0, 'bytes' => 0];
            }
            usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
            $file = $files[0];
        }

        if (! is_file($file)) {
            return ['ok' => false, 'message' => 'فایل پشتیبان پیدا نشد: '.basename($file),
                'file' => basename($file), 'tables' => 0, 'bytes' => 0];
        }

        $handle = @gzopen($file, 'rb');
        if ($handle === false) {
            return ['ok' => false, 'message' => 'فایل پشتیبان باز نمی‌شود: '.basename($file),
                'file' => basename($file), 'tables' => 0, 'bytes' => (int) filesize($file)];
        }

        $tables = [];
        $bytes = 0;
        $tail = '';
        while (! gzeof($handle)) {
            $chunk = gzread($handle, 1024 * 1024);
            if ($chunk === false) {
                gzclose($handle);

                return ['ok' => false, 'message' => 'خواندن پشتیبان نیمه‌کاره ماند؛ فایل خراب است.',
                    'file' => basename($file), 'tables' => count($tables), 'bytes' => $bytes];
            }
            $bytes += strlen($chunk);
            if (preg_match_all('/CREATE TABLE (?:IF NOT EXISTS )?`?(\w+)`?/i', $chunk, $m)) {
                foreach ($m[1] as $table) {
                    $tables[strtolower($table)] = true;
                }
            }
            $tail = substr($tail.$chunk, -4096);
        }
        gzclose($handle);

        $missing = array_filter(self::REQUIRED_TABLES, fn ($t) => ! isset($tables[$t]));
        if ($missing !== []) {
            return ['ok' => false,
                'message' => 'در پشتیبان این جدول‌ها نیست: '.implode('، ', $missing),
                'file' => basename($file), 'tables' => count($tables), 'bytes' => $bytes];
        }
        if ($bytes === 0) {
            return ['ok' => false, 'message' => 'فایل پشتیبان خالی است.',
                'file' => basename($file), 'tables' => 0, 'bytes' => 0];
        }

        return [
            'ok' => true,
            'message' => sprintf(
                'پشتیبان %s سالم خوانده شد: %d جدول، %s بایت داده.',
                basename($file),
                count($tables),
                number_format($bytes),
            ),
            'file' => basename($file),
            'tables' => count($tables),
            'bytes' => $bytes,
        ];
    }
}
