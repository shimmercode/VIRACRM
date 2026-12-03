<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * REQ-15.01 — configurable settings (§15).
 *
 * Values are read through a request-scoped cache so a page that renders twenty
 * labels does not issue twenty queries. Writes go through `set()`, which keeps
 * `settings_history` so a changed threshold can be explained later.
 */
class Setting extends Model
{
    protected $fillable = ['key', 'value', 'type', 'group', 'title', 'description'];

    /** @var array<string, mixed>|null */
    private static ?array $cache = null;

    /**
     * Settings whose value is fixed by a written requirement rather than by an
     * administrator. They stay in the table — the value, its history and the
     * audit trail are real — but the screen states them instead of offering an
     * input, and the save path refuses them.
     *
     * reminders.invoice_offset_days is the only entry today. The client
     * requirement names the number ("دو روز تقویمی پیش از تاریخ ثبت‌شده
     * فاکتور") and WorkItem::REMINDER_DAYS implements it, so editing this row
     * could never change behaviour. The key was editable and unread for a long
     * time; this list is what stops the screen and the code from disagreeing
     * about it again.
     *
     * @var list<string>
     */
    public const LOCKED = [
        'reminders.invoice_offset_days',

        /*
         * The display calendar is Jalali and only Jalali. resources/views/
         * components/fa-date.blade.php states the rule and the reason: every
         * date the interface shows goes through it, and a Gregorian date in a
         * Persian screen «reads as a typo rather than as the wrong calendar».
         * The setting offered a choice between «شمسی یا میلادی» that no code
         * implemented — the same shape of lie as the reminder offset. There is
         * no Gregorian rendering path to switch to, so the choice is withdrawn
         * rather than built; building one would contradict the component that
         * every screen already trusts.
         */
        'calendar.display',
    ];

    public static function isLocked(string $key): bool
    {
        return in_array($key, self::LOCKED, true);
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        if (self::$cache === null) {
            try {
                self::$cache = self::query()->pluck('value', 'key')->all();
            } catch (\Throwable) {
                // Settings may be read before migrations run (e.g. installer).
                self::$cache = [];
            }
        }

        if (! array_key_exists($key, self::$cache)) {
            return $default;
        }

        return self::cast(self::$cache[$key]);
    }

    public static function set(string $key, mixed $value, ?int $userId = null): void
    {
        $record = self::query()->firstOrNew(['key' => $key]);
        $old = $record->exists ? $record->value : null;

        $record->value = is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : (string) $value;
        $record->fill(['type' => $record->type ?? 'string']);
        $record->save();

        SettingsHistory::create([
            'key' => $key,
            'old_value' => $old,
            'new_value' => $record->value,
            'changed_by' => $userId,
        ]);

        self::$cache = null;
    }

    public static function forget(): void
    {
        self::$cache = null;
    }

    private static function cast(?string $value): mixed
    {
        if ($value === null) {
            return null;
        }

        if (is_numeric($value)) {
            return str_contains($value, '.') ? (float) $value : (int) $value;
        }

        return match (mb_strtolower($value)) {
            'true' => true,
            'false' => false,
            'null' => null,
            default => $value,
        };
    }
}
