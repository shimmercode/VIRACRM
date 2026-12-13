<?php

namespace Database\Seeders;

use App\Models\Setting;
use App\Services\Pdf\PdfTemplates;
use Illuminate\Database\Seeder;

/**
 * REQ-15.01 — configurable settings.
 *
 * §2 and §15 require the expiry warning thresholds to be adjustable without
 * code changes, so they are seeded here and read via Setting::get().
 */
class SettingsSeeder extends Seeder
{
    public function run(): void
    {
        $settings = [
            ['key' => 'contracts.expiry_warning_days', 'value' => '30', 'type' => 'integer',
             'group' => 'contracts', 'title' => 'آستانهٔ هشدار انقضای قرارداد (روز)',
             'description' => 'قراردادهایی که تا این تعداد روز آینده پایان می‌یابند هشدار می‌گیرند.'],

            ['key' => 'general.company_name', 'value' => 'ویرا آژانس', 'type' => 'string',
             'group' => 'general', 'title' => 'نام شرکت',
             'description' => 'در سربرگ قراردادها و پیام‌ها استفاده می‌شود.'],

            /*
             * This row is kept, and is deliberately read-only.
             *
             * The client requirement fixes the number: «سیستم باید دو روز
             * تقویمی پیش از تاریخ ثبت‌شده فاکتور، یک یادآوری در کارتابل اصلی و
             * داشبورد مدیر ایجاد کند.» A requirement that names its own number
             * is not a setting, and WorkItem::REMINDER_DAYS is the single source
             * of truth for it.
             *
             * The row used to be presented as an editable field whose help text
             * said it controlled when reminders are sent. It controlled nothing:
             * there is no read of this key anywhere in the application. An
             * administrator could change it, watch nothing happen, and have no
             * way to find out why. Deleting the row outright was the other
             * option and was rejected — a value that exists in the database and
             * in settings_history should not vanish without a trace. It is now
             * rendered as a stated fact rather than an input, with the source of
             * the number named on screen. Setting::isLocked() owns that list, so
             * the screen and the save path cannot disagree about it.
             */
            ['key' => 'reminders.invoice_offset_days', 'value' => '2', 'type' => 'integer',
             'group' => 'reminders', 'title' => 'یادآوری پیش از موعد صورت‌حساب (روز)',
             'description' => 'طبق سند نیازمندی‌ها ثابت است و از این صفحه تغییر نمی‌کند؛ دو روز تقویمی پیش از سررسید، کارتابل و داشبورد مدیر مورد را نشان می‌دهند.'],

            /* Fixed for the same reason as the reminder offset: the interface
               renders Jalali through components/fa-date.blade.php and has no
               Gregorian path at all. The old help text promised a choice
               («شمسی یا میلادی») that no code implemented. */
            ['key' => 'calendar.display', 'value' => 'jalali', 'type' => 'string',
             'group' => 'general', 'title' => 'تقویم نمایشی',
             'description' => 'همیشه شمسی. همهٔ تاریخ‌های رابط کاربری از یک مسیر شمسی نمایش داده می‌شوند و مسیر میلادی وجود ندارد.'],

            /*
             * ── BACKUP RETENTION — THE OWNER'S THREE NUMBERS ────────────────
             *
             * These rows are why the settings screen can show and change retention
             * at all. Before them, the only retention value in the product was
             * `config/vira.php` => [daily 7, weekly 4, monthly 6], a hardcoded
             * array nothing on the screen could reach — while the decision
             * register recorded a different answer (30/15/7/3) that the owner had
             * never approved either. Two contradictory numbers, neither editable,
             * neither decided.
             *
             * The values seeded here are those same legacy defaults, and that is
             * deliberate: an UPGRADE must not silently change how long an existing
             * installation keeps its backups. On a FRESH install the installer
             * overwrites all three with what the operator typed (see
             * InstallController::finish), so the shipped number is only ever a
             * starting point for a brand-new system, never a decision imposed on
             * an existing one.
             *
             * type=integer is what makes the save path reject "abc" and the
             * settings screen render a number input rather than a free-text box.
             */
            ['key' => 'backup.retain_daily', 'value' => '7', 'type' => 'integer',
             'group' => 'backup', 'title' => 'نگهداری نسخهٔ روزانه (تعداد)',
             'description' => 'تعداد نسخهٔ روزانهٔ پشتیبان که نگه داشته می‌شود. صفر یعنی این سطح نگه داشته نشود.'],

            ['key' => 'backup.retain_weekly', 'value' => '4', 'type' => 'integer',
             'group' => 'backup', 'title' => 'نگهداری نسخهٔ هفتگی (تعداد)',
             'description' => 'تعداد نسخهٔ هفتگی که نگه داشته می‌شود؛ از هر هفتهٔ ISO جدیدترین نسخه انتخاب می‌شود.'],

            ['key' => 'backup.retain_monthly', 'value' => '6', 'type' => 'integer',
             'group' => 'backup', 'title' => 'نگهداری نسخهٔ ماهانه (تعداد)',
             'description' => 'تعداد نسخهٔ ماهانه که نگه داشته می‌شود؛ از هر ماه جدیدترین نسخه انتخاب می‌شود.'],
        ];

        /*
         * §15 / REQ-15.01 — «قالب‌های PDF». The editable copy on generated
         * documents is defined once in PdfTemplates and seeded from there, so
         * the screen, the seeder and the documents cannot describe different
         * sets of templates.
         */
        $settings = array_merge($settings, PdfTemplates::definitions());

        foreach ($settings as $setting) {
            // firstOrCreate, not updateOrCreate: an administrator who changed a
            // threshold must not have it reset by a deploy that re-runs seeders.
            $row = Setting::firstOrCreate(['key' => $setting['key']], $setting);

            /*
             * The VALUE is never rewritten — that is what the comment above
             * protects. The wording is different: a title or description that
             * misdescribes what a key does is a defect in the product, and
             * leaving it in place because a row already exists means the defect
             * can never be fixed on an installed system.
             *
             * This matters here specifically: reminders.invoice_offset_days used
             * to be described as "تعداد روز پیش از سررسید که یادآوری ارسال
             * می‌شود", which reads as though it controls reminder timing. It
             * does not, and no deploy could correct the sentence until now.
             */
            if (! $row->wasRecentlyCreated) {
                $wording = array_intersect_key($setting, array_flip(['title', 'description', 'group', 'type']));
                $row->fill($wording);

                if ($row->isDirty()) {
                    $row->save();
                }
            }
        }

        Setting::forget();

        $this->command?->info('Settings: ' . count($settings) . ' ensured.');
    }
}
