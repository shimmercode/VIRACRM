<?php

declare(strict_types=1);

namespace App\Services\Pdf;

use App\Models\Setting;

/**
 * §15 / REQ-15.01 — «قالب‌های PDF»: the editable copy that appears on every
 * generated document.
 *
 * WHAT IS CONFIGURABLE AND WHAT IS NOT
 * -----------------------------------
 * The client's §15 list names PDF templates among the things an administrator
 * should be able to change without a code change. What they mean is the text
 * an office stamps on a document: the company line, the notice on a
 * confidential sheet, the footer that says what the paper is.
 *
 * What is deliberately NOT configurable is the document's *structure* — the
 * table of accesses, the payslip's earnings lines, the month totals. Those are
 * computed from the database and a typo in a template must never be able to
 * produce a financially wrong document. A template is copy, not logic.
 *
 * WHERE THE VALUES LIVE
 * ---------------------
 * In `settings`, alongside every other §15 toggle, so a change is recorded in
 * `settings_history` with who changed it and when. No new table: a template is
 * a setting, and inventing a second configuration mechanism for it would mean
 * two places to look and two audit trails to read.
 *
 * WHY DEFAULTS ARE IN CODE
 * ------------------------
 * A deployment that has never run the seeder, or whose settings row was
 * deleted, must still print a sensible footer. Falling back to an empty string
 * would silently produce documents with a blank where a confidentiality
 * warning belongs — the failure this whole module exists to prevent.
 */
final class PdfTemplates
{
    /** The placeholder an administrator may use to insert the project code. */
    public const PROJECT_CODE = '{{project_code}}';

    /**
     * Which tokens each document type actually substitutes.
     *
     * Listing every token beside every field was wrong: `period_label` means
     * nothing in a project footer and would never be replaced there, so an
     * administrator who typed it would get it printed verbatim on the document.
     * This is the same table the render calls use, kept next to them.
     *
     * @var array<string, list<string>>
     */
    public const DOC_TOKENS = [
        'project' => ['project_code', 'project_title', 'generated_at'],
        'credential' => ['project_code', 'project_title'],
        'payslip' => ['period_label'],
    ];

    /**
     * The document type a settings key belongs to, or null if it is not one.
     *
     * The screen renders settings by key, so it needs the reverse of key().
     * Parsing it in the template with explode() would be a second, silent
     * definition of the key format.
     */
    public static function docTypeFromKey(string $key): ?string
    {
        if (! preg_match('/^pdf\.([a-z]+)\.(title|notice|footer)$/', $key, $m)) {
            return null;
        }

        return in_array($m[1], self::DOC_TYPES, true) ? $m[1] : null;
    }

    /**
     * The tokens valid for one document type.
     *
     * @return array<string, string>
     */
    public static function tokensFor(string $docType): array
    {
        $all = self::tokens();

        return array_intersect_key(
            $all,
            array_flip(self::DOC_TOKENS[$docType] ?? []),
        );
    }

    /**
     * Human-readable description of every token, shown beside the field.
     *
     * The settings screen showed a raw `{{generated_at}}` inside the textarea
     * with nothing explaining it, so an administrator could not tell a
     * placeholder from a typo. The tokens are documented here instead, next to
     * the values they substitute.
     *
     * @return array<string, string> token => what it becomes
     */
    public static function tokens(): array
    {
        return [
            'project_code' => 'کد پروژه',
            'project_title' => 'عنوان پروژه',
            'generated_at' => 'تاریخ و ساعت تولید سند',
            'period_label' => 'دورهٔ حقوقی',
        ];
    }

    /** The document types that carry editable copy. */
    public const DOC_TYPES = ['project', 'credential', 'payslip'];

    /**
     * Built-in copy, used when a setting is absent or blank.
     *
     * @var array<string, array{title: string, notice: string, footer: string}>
     */
    private const DEFAULTS = [
        'project' => [
            'title' => 'گزارش پروژه',
            'notice' => '',
            // The original footer carried a security statement — that the
            // public report deliberately omits credentials. Rewriting it as a
            // generic line would have quietly deleted that warning from every
            // project PDF, so the sentence is preserved here and the
            // {{generated_at}} token keeps the timestamp it also had.
            'footer' => 'این سند فقط اطلاعات عمومی پروژه را شامل می‌شود. '
                . 'دسترسی‌های فنی پروژه (نام کاربری، نشانی سامانه‌ها و رمزها) عمداً در این '
                . 'سند نیامده‌اند و تنها با مجوز جداگانه و از مسیر مستقل قابل دریافت‌اند. '
                . 'سند تولیدشده در {{generated_at}} — ویرا.',
        ],
        'credential' => [
            'title' => 'دسترسی‌های محرمانهٔ پروژه',
            'notice' => 'محرمانه. این سند شامل رمزهای عبور دسترسی‌های پروژه است. نگهداری، ارسال یا چاپ آن فقط برای افراد مجاز است. پس از استفاده، نسخهٔ چاپی و فایل را از بین ببرید.',
            'footer' => 'ویرا — سند محرمانهٔ دسترسی‌ها. بازتولید یا توزیع این سند بدون مجوز ممنوع است.',
        ],
        'payslip' => [
            'title' => 'فیش حقوقی',
            'notice' => 'محرمانه. این سند اطلاعات حقوق و دستمزد کارمند را در بر دارد و فقط برای خود او و واحد مالی است.',
            'footer' => 'ویرا — فیش حقوقی. مبالغ به ریال است.',
        ],
    ];

    /** The settings key for a given document type and field. */
    public static function key(string $docType, string $field): string
    {
        return "pdf.{$docType}.{$field}";
    }

    /**
     * The configured value, or the built-in default.
     *
     * A blank row is treated as absent on purpose: an administrator who clears
     * the field expects the sensible default back, not an empty notice on a
     * document that has to carry a warning.
     */
    public static function get(string $docType, string $field): string
    {
        $fallback = self::DEFAULTS[$docType][$field] ?? '';

        $value = Setting::get(self::key($docType, $field));

        if ($value === null) {
            return $fallback;
        }

        $value = trim((string) $value);

        return $value === '' ? $fallback : $value;
    }

    /**
     * Render the copy for a document, with placeholders substituted.
     *
     * Text is escaped at the call site by the document classes (they already
     * escape every interpolated value); this only substitutes a whitelist of
     * tokens so an administrator cannot inject markup that the PDF engine would
     * interpret.
     *
     * @param  array<string, string>  $tokens
     */
    public static function render(string $docType, string $field, array $tokens = []): string
    {
        $text = self::get($docType, $field);

        foreach ($tokens as $token => $replacement) {
            if (! is_string($replacement)) {
                continue;
            }

            $text = str_replace('{{' . $token . '}}', $replacement, $text);
        }

        return $text;
    }

    /**
     * Every editable row, for the settings screen to group and for tests to
     * iterate. Returned as setting-shaped arrays so the seeder and the docs
     * generator describe the same rows.
     *
     * @return list<array{key:string,value:string,type:string,group:string,title:string,description:string}>
     */
    public static function definitions(): array
    {
        $definitions = [];

        $labels = [
            'title' => 'عنوان سند',
            'notice' => 'هشدار بالای سند',
            'footer' => 'پانویس سند',
        ];

        $docNames = [
            'project' => 'گزارش پروژه',
            'credential' => 'سند دسترسی‌ها',
            'payslip' => 'فیش حقوقی',
        ];

        foreach (self::DOC_TYPES as $docType) {
            foreach (['title', 'notice', 'footer'] as $field) {
                $definitions[] = [
                    'key' => self::key($docType, $field),
                    'value' => self::DEFAULTS[$docType][$field],
                    'type' => 'text',
                    'group' => 'pdf',
                    'title' => $labels[$field] . ' — ' . $docNames[$docType],
                    'description' => $field === 'notice' && self::DEFAULTS[$docType][$field] === ''
                        ? 'برای این سند هشدار خالی است؛ اگر متنی بنویسید بالای سند چاپ می‌شود.'
                        : 'این متن روی سند تولیدشده چاپ می‌شود. تغییر آن در تاریخچهٔ تنظیمات ثبت می‌شود.',
                ];
            }
        }

        return $definitions;
    }
}
